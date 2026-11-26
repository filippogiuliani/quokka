"""Snooze and scheduled sending, done by the sorter (it reads every mailbox each round, also with Quokka closed).

Snooze: Quokka asks to put emails away until a time. They go to the mailbox's "Posticipate" folder ("Snoozed" in
English; made the first time); at that time they come back to INBOX unread, so they are new again (a notification,
the top of the list). An email taken out of that folder before then simply stays where it was put.

Scheduled sending: Quokka saves the email (as a draft: Bcc and attachments included) in the "Programmate" folder
("Scheduled") of the mailbox open in the page, and tells the sorter when, and from which of the person's mailboxes.
At that time the sorter sends it through that mailbox's SMTP server, puts a copy in its Sent folder and deletes it
from "Programmate". Deleting it from "Programmate" before then is cancelling it. After MAX_TRIES failed sends it is
left there, starred. Once the email has gone out it is never sent again, even when what follows (taking it out of
"Programmate") fails: that is tried again on the next rounds.

Both find the email again by its Message-ID (uids change when an email moves).
"""
import datetime
import email
import email.policy
import email.utils
import imaplib
import logging
import re
import time

import inbox

log = logging.getLogger('sorter')

MAX_TRIES = 5
MAX_UIDS = 200
FOLDERS = {'snooze': ('Posticipate', 'Snoozed'), 'schedule': ('Programmate', 'Scheduled')}

SCHEMA = '''
CREATE TABLE IF NOT EXISTS snoozed (account TEXT NOT NULL, message_id TEXT NOT NULL, folder TEXT NOT NULL,
    until TEXT NOT NULL, PRIMARY KEY (account, message_id));
CREATE TABLE IF NOT EXISTS scheduled (account TEXT NOT NULL, message_id TEXT NOT NULL, folder TEXT NOT NULL,
    send_from TEXT NOT NULL, at TEXT NOT NULL, tries INTEGER NOT NULL DEFAULT 0, failed INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (account, message_id));
CREATE TABLE IF NOT EXISTS woken (account TEXT NOT NULL, message_id TEXT NOT NULL, at TEXT NOT NULL DEFAULT (datetime('now')),
    PRIMARY KEY (account, message_id));
'''
GIVE_UP_DAYS = 7          # a snoozed email that cannot come back for this long is forgotten (its folder was deleted…)


def init(conn):
    conn.executescript(SCHEMA)
    # sent = 1: it went out, only taking it out of the schedule folder is left (never sent again)
    if 'sent' not in {r[1] for r in conn.execute('PRAGMA table_info(scheduled)')}:
        conn.execute('ALTER TABLE scheduled ADD COLUMN sent INTEGER NOT NULL DEFAULT 0')


def _when(value):
    """An ISO time from Quokka → UTC 'YYYY-MM-DD HH:MM:SS' (as sqlite's datetime('now')), or None"""
    try:
        t = datetime.datetime.fromisoformat(str(value or '').replace('Z', '+00:00'))
    except ValueError:
        return None
    if t.tzinfo is None:
        return None
    return t.astimezone(datetime.timezone.utc).strftime('%Y-%m-%d %H:%M:%S')


def _now():
    return datetime.datetime.now(datetime.timezone.utc).strftime('%Y-%m-%d %H:%M:%S')


def folder(imap, kind, lang='it', create=True):
    """The mailbox's snooze or schedule folder (quoted, as IMAP writes it), made and subscribed when missing"""
    names = FOLDERS[kind]
    for flags, raw in inbox._listing(imap):
        if '\\noselect' in flags:
            continue
        shown = inbox._utf7_decode(raw.strip('"').replace('\\"', '"').replace('\\\\', '\\'))
        last = re.split(r'[./]', shown)[-1]
        if last.lower() in (n.lower() for n in names):
            return raw if raw.startswith('"') else inbox._quote(raw)
    if not create:
        return ''
    name = inbox._imap_name(names[1] if lang == 'en' else names[0])
    typ, data = imap.create(name)
    if typ != 'OK' and not any(b'ALREADYEXISTS' in (d or b'').upper() for d in data or []):
        raise RuntimeError(f'create {name}: {data}')
    imap.subscribe(name)
    return name


def shown(raw):
    """A quoted IMAP name → the name as people (and Quokka) read it"""
    return inbox._utf7_decode(raw.strip('"').replace('\\"', '"').replace('\\\\', '\\'))


def _message_ids(imap, uids):
    """{uid: Message-ID} of these emails of the selected folder"""
    out = {}
    typ, data = imap.uid('FETCH', ','.join(map(str, uids)), '(UID BODY.PEEK[HEADER.FIELDS (MESSAGE-ID)])')
    for part in data or []:
        if not isinstance(part, tuple):
            continue
        m = re.search(rb'UID (\d+)', part[0])
        mid = re.search(rb'^message-id:\s*(<[^>\r\n]+>)', part[1] or b'', re.I | re.M)
        if m and mid:
            out[int(m.group(1))] = mid.group(1).decode('utf-8', 'replace')
    return out


def _find(imap, message_id):
    """The uid of the email with this Message-ID in the selected folder, or None when it is not there.
    A search the server refuses raises: "not there" would mean cancelled or moved away."""
    clean = message_id.replace('\\', '').replace('"', '')
    typ, data = imap.uid('SEARCH', None, 'HEADER', 'Message-ID', f'"{clean}"')
    if typ != 'OK':
        raise imaplib.IMAP4.error(f'search: {data}')
    uids = [int(u) for u in ((data or [b''])[0] or b'').split()]
    return max(uids) if uids else None


def _session(service, connect, account):
    acc = next((a for a in service.accounts() if a['user'] == account), None)
    return connect(acc) if acc and connect else None


# ---------- what Quokka asks (push.Service) ----------

def handle_snooze(service, data, connect):
    """{account, folder (as Quokka writes it) | role, uids, until (ISO, with its zone), lang} → {ok, folder}"""
    account = service.watched(data.get('account'))
    until = _when(data.get('until'))
    try:
        uids = sorted({int(u) for u in (data.get('uids') or [])[:MAX_UIDS] if int(u) > 0})
    except (TypeError, ValueError):
        uids = []
    source = inbox._imap_name(str(data.get('folder') or 'INBOX'))
    if not account:
        return 404, {'error': 'not_watched'}
    if not uids or not until or not source or until <= _now():
        return 400, {'error': 'invalid'}
    try:
        imap = _session(service, connect, account)
    except Exception as e:
        log.warning('%s: snooze: %s: %s', account, type(e).__name__, e)
        return 502, {'error': 'imap'}
    if not imap:
        return 404, {'error': 'not_watched'}
    try:
        target = folder(imap, 'snooze', str(data.get('lang') or 'it')[:2])
        if imap.select(source)[0] != 'OK':
            return 502, {'error': 'imap'}
        ids = _message_ids(imap, uids)
        movable = [u for u in uids if u in ids]
        if not movable:
            return 409, {'error': 'no_message_id'}
        if not inbox.move(imap, ','.join(map(str, movable)), target):
            return 502, {'error': 'imap'}
        with service.conn() as c:
            init(c)
            c.executemany('INSERT INTO snoozed (account, message_id, folder, until) VALUES (?,?,?,?) ON CONFLICT (account, message_id) '
                          'DO UPDATE SET folder = excluded.folder, until = excluded.until',
                          [(account, ids[u], target, until) for u in movable])
            if source == '"INBOX"':           # out of "All mailboxes" at once (the next round would do it too)
                c.executemany("DELETE FROM inbox WHERE account = ? AND role = 'inbox' AND uid = ?", [(account, u) for u in movable])
        log.info('%s: %d emails snoozed until %s UTC', account, len(movable), until)
        return 200, {'ok': True, 'folder': shown(target), 'count': len(movable)}
    except Exception as e:
        log.warning('%s: snooze: %s: %s', account, type(e).__name__, e)
        return 502, {'error': 'imap'}
    finally:
        _logout(imap)


def handle_snoozed(service, data):
    """{account} → {folder, emails [{message_id, until}]}: what comes back when (for the email's banner in Quokka)"""
    account = service.watched(data.get('account'))
    if not account:
        return 404, {'error': 'not_watched'}
    with service.conn() as c:
        init(c)
        rows = c.execute('SELECT message_id, folder, until FROM snoozed WHERE account = ? ORDER BY until', (account,)).fetchall()
    return 200, {'emails': [{'message_id': r[0], 'folder': shown(r[1]), 'until': r[2].replace(' ', 'T') + 'Z'} for r in rows]}


def handle_unsnooze(service, data, connect):
    """{account, message_id}: back to INBOX now"""
    account = service.watched(data.get('account'))
    mid = str(data.get('message_id') or '')
    if not account or not mid:
        return 400, {'error': 'invalid'}
    with service.conn() as c:
        init(c)
        c.execute('UPDATE snoozed SET until = ? WHERE account = ? AND message_id = ?', ('2000-01-01 00:00:00', account, mid))
    try:
        imap = _session(service, connect, account)
    except Exception:
        return 200, {'ok': True, 'later': True}       # the next round does it
    if not imap:
        return 404, {'error': 'not_watched'}
    try:
        with service.conn() as c:
            wake(c, account, imap)
        return 200, {'ok': True}
    finally:
        _logout(imap)


def handle_schedule_folder(service, data, connect):
    """{account, lang} → {folder}: the schedule folder of the mailbox open in the page, made when missing"""
    account = service.watched(data.get('account'))
    if not account:
        return 404, {'error': 'not_watched'}
    try:
        imap = _session(service, connect, account)
        if not imap:
            return 404, {'error': 'not_watched'}
    except Exception as e:
        log.warning('%s: schedule folder: %s: %s', account, type(e).__name__, e)
        return 502, {'error': 'imap'}
    try:
        return 200, {'folder': shown(folder(imap, 'schedule', str(data.get('lang') or 'it')[:2]))}
    except Exception as e:
        log.warning('%s: schedule folder: %s: %s', account, type(e).__name__, e)
        return 502, {'error': 'imap'}
    finally:
        _logout(imap)


def handle_schedule(service, data, connect):
    """{account (where it was saved), from (the mailbox it leaves from), folder, uid, at} → {ok}"""
    account = service.watched(data.get('account'))
    send_from = service.watched(data.get('from') or data.get('account'))
    at = _when(data.get('at'))
    source = inbox._imap_name(str(data.get('folder') or ''))
    try:
        uid = int(data.get('uid'))
    except (TypeError, ValueError):
        uid = 0
    if not account or not send_from:
        return 404, {'error': 'not_watched'}
    if not at or not source or uid < 1:
        return 400, {'error': 'invalid'}
    try:
        imap = _session(service, connect, account)
        if not imap:
            return 404, {'error': 'not_watched'}
    except Exception as e:
        log.warning('%s: schedule: %s: %s', account, type(e).__name__, e)
        return 502, {'error': 'imap'}
    try:
        if imap.select(source)[0] != 'OK':
            return 502, {'error': 'imap'}
        mid = _message_ids(imap, [uid]).get(uid)
        if not mid:
            return 409, {'error': 'no_message_id'}
        with service.conn() as c:
            init(c)
            c.execute('INSERT INTO scheduled (account, message_id, folder, send_from, at) VALUES (?,?,?,?,?) '
                      'ON CONFLICT (account, message_id) DO UPDATE SET folder = excluded.folder, send_from = excluded.send_from, '
                      'at = excluded.at, tries = 0, failed = 0, sent = 0', (account, mid, source, send_from, at))
        log.info('%s: an email scheduled for %s UTC, from %s', account, at, send_from)
        return 200, {'ok': True}
    except Exception as e:
        log.warning('%s: schedule: %s: %s', account, type(e).__name__, e)
        return 502, {'error': 'imap'}
    finally:
        _logout(imap)


def handle_scheduled(service, data):
    """{account} → {emails [{message_id, at, from, failed}]}"""
    account = service.watched(data.get('account'))
    if not account:
        return 404, {'error': 'not_watched'}
    with service.conn() as c:
        init(c)
        rows = c.execute('SELECT message_id, at, send_from, failed FROM scheduled WHERE account = ? AND sent = 0 ORDER BY at', (account,)).fetchall()
    return 200, {'emails': [{'message_id': r[0], 'at': r[1].replace(' ', 'T') + 'Z', 'from': r[2], 'failed': bool(r[3])} for r in rows]}


def _logout(imap):
    try:
        imap.logout()
    except Exception:
        pass


# ---------- each round (sorter.main) ----------

def wake(conn, account, imap, now=None):
    """The snoozed emails whose time came: back to INBOX, unread. Returns how many.
    One that cannot be moved now stays snoozed and is tried again next round (forgotten after GIVE_UP_DAYS);
    one no longer in the folder (someone moved it) is simply forgotten. Those that came back are remembered
    (woken) so that the round does not run the rules and the automatic reply on them again."""
    init(conn)
    now = now or _now()
    rows = conn.execute('SELECT message_id, folder, until FROM snoozed WHERE account = ? AND until <= ?', (account, now)).fetchall()
    back = 0
    for mid, raw, until in rows:
        done = False
        try:
            if imap.select(raw)[0] == 'OK':
                uid = _find(imap, mid)
                if not uid:
                    done = True                            # taken out of the folder by hand: nothing to do
                else:
                    imap.uid('STORE', str(uid), '-FLAGS', '(\\Seen)')
                    if inbox.move(imap, str(uid), 'INBOX'):
                        conn.execute('INSERT OR REPLACE INTO woken (account, message_id) VALUES (?, ?)', (account, mid))
                        back += 1
                        done = True
                    else:
                        log.warning('%s: a snoozed email could not go back to INBOX: tried again next round', account)
            else:
                log.warning('%s: snooze folder %s cannot be opened: tried again next round', account, raw)
        except (imaplib.IMAP4.error, OSError) as e:
            log.warning('%s: snoozed email back: %s: %s', account, type(e).__name__, e)
        if not done and until < _ago(now, GIVE_UP_DAYS):
            log.warning('%s: a snoozed email could not come back for %d days: forgotten', account, GIVE_UP_DAYS)
            done = True
        if done:
            conn.execute('DELETE FROM snoozed WHERE account = ? AND message_id = ?', (account, mid))
        conn.commit()
    if back:
        log.info('%s: %d snoozed emails back in INBOX', account, back)
    return back


def _ago(now, days):
    t = datetime.datetime.strptime(now, '%Y-%m-%d %H:%M:%S') - datetime.timedelta(days=days)
    return t.strftime('%Y-%m-%d %H:%M:%S')


def woken(conn, account):
    """Message-IDs of the emails that came back from snooze and the round has not seen yet"""
    init(conn)
    conn.execute("DELETE FROM woken WHERE at < datetime('now', '-2 days')")
    return {r[0] for r in conn.execute('SELECT message_id FROM woken WHERE account = ?', (account,))}


def forget_woken(conn, account, message_id):
    conn.execute('DELETE FROM woken WHERE account = ? AND message_id = ?', (account, message_id))


def send_due(conn, account, imap, accounts, password_of, connect_imap, smtp_connect, now=None):
    """The scheduled emails saved in this mailbox whose time came: sent. Returns how many.
    Once the server took an email it is marked sent at once: taking it out of the folder may fail and is tried again,
    but the email never goes out twice."""
    init(conn)
    for mid, raw in conn.execute('SELECT message_id, folder FROM scheduled WHERE account = ? AND sent = 1', (account,)).fetchall():
        _take_out(conn, account, imap, mid, raw)
    rows = conn.execute('SELECT message_id, folder, send_from, tries FROM scheduled WHERE account = ? AND failed = 0 AND sent = 0 AND at <= ?',
                        (account, now or _now())).fetchall()
    sent = 0
    for mid, raw, send_from, tries in rows:
        try:
            if imap.select(raw)[0] != 'OK':
                raise RuntimeError('schedule folder gone')
            uid = _find(imap, mid)
            if not uid:                                   # deleted (cancelled) or moved away: nothing to send
                conn.execute('DELETE FROM scheduled WHERE account = ? AND message_id = ?', (account, mid))
                conn.commit()
                log.info('%s: a scheduled email is no longer there: not sent', account)
                continue
            typ, data = imap.uid('FETCH', str(uid), '(BODY.PEEK[])')
            original = next((d[1] for d in data or [] if isinstance(d, tuple)), None)
            if typ != 'OK' or not original:
                raise RuntimeError('fetch')
            acc = next((a for a in accounts if a['user'].lower() == send_from.lower()), None)
            if not acc:
                raise RuntimeError(f'{send_from} is not read by the sorter')
            msg, rcpt = outgoing(original)
            if not rcpt:
                raise ValueError('no recipients')
            smtp = smtp_connect(acc, password_of(acc))
            try:
                smtp.sendmail(email.utils.parseaddr(str(msg.get('From', '')))[1] or send_from, rcpt, msg.as_bytes())
            finally:
                try:
                    smtp.quit()
                except Exception:
                    pass
        except Exception as e:
            log.warning('%s: scheduled email: %s: %s', account, type(e).__name__, e)
            failed = tries + 1 >= MAX_TRIES
            conn.execute('UPDATE scheduled SET tries = tries + 1, failed = ? WHERE account = ? AND message_id = ?',
                         (1 if failed else 0, account, mid))
            conn.commit()
            if failed:
                try:                                       # left in the folder, starred: it was not sent
                    uid = _find(imap, mid)
                    uid and imap.uid('STORE', str(uid), '+FLAGS', '(\\Flagged)')
                except Exception:
                    pass
            continue
        # it went out: from here on nothing sends it again
        conn.execute('UPDATE scheduled SET sent = 1 WHERE account = ? AND message_id = ?', (account, mid))
        conn.commit()
        sent += 1
        log.info('%s: scheduled email sent from %s to %d recipients', account, send_from, len(rcpt))
        _to_sent(acc, msg, imap if acc['user'].lower() == account.lower() else None, connect_imap)
        _take_out(conn, account, imap, mid, raw)
    return sent


def _take_out(conn, account, imap, mid, raw):
    """A sent email out of the schedule folder; when it fails the row stays (sent = 1) and the next round tries again"""
    try:
        if imap.select(raw)[0] != 'OK':
            raise imaplib.IMAP4.error('schedule folder gone')
        uid = _find(imap, mid)
        if uid:
            imap.uid('STORE', str(uid), '+FLAGS', '(\\Deleted)')
            imap.uid('EXPUNGE', str(uid)) if 'UIDPLUS' in {str(c).upper() for c in (imap.capabilities or ())} else imap.expunge()
        conn.execute('DELETE FROM scheduled WHERE account = ? AND message_id = ?', (account, mid))
    except Exception as e:
        log.warning('%s: a sent scheduled email could not leave the folder (tried again): %s: %s', account, type(e).__name__, e)
    conn.commit()


def outgoing(raw):
    """A saved draft → (the message to send, its recipients): no Bcc header, no draft headers, today's date"""
    msg = email.message_from_bytes(raw, policy=email.policy.SMTP)
    rcpt = []
    for key in ('To', 'Cc', 'Bcc'):
        rcpt += [a for _, a in email.utils.getaddresses(msg.get_all(key, [])) if '@' in a]
    for key in ('Bcc', 'X-Draft-Info', 'Date'):
        del msg[key]
    msg['Date'] = email.utils.format_datetime(datetime.datetime.now().astimezone())
    seen, unique = set(), []
    for a in rcpt:
        if a.lower() not in seen:
            seen.add(a.lower())
            unique.append(a)
    return msg, unique


def _to_sent(acc, msg, imap, connect_imap):
    """A copy of what was sent in the Sent folder of the mailbox it left from (failing here never resends it)"""
    own = imap is None
    try:
        if own:
            imap = connect_imap(acc)
        sent = inbox.system_folders(imap).get('sent')
        if sent:
            imap.append(sent[0], '(\\Seen)', imaplib.Time2Internaldate(time.time()), msg.as_bytes())
    except Exception as e:
        log.warning('%s: copy in Sent: %s: %s', acc['user'], type(e).__name__, e)
    finally:
        if own and imap is not None:
            _logout(imap)
