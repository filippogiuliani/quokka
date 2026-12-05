"""To do, as in Outlook: an email with the star (IMAP's \\Flagged, the same flag Outlook's flag is) is something to do.

"Da fare" in Quokka lists the starred emails of every folder of every mailbox (not Trash and Spam), each with its due
date if it has one; "Done" takes the star off (and puts $Completed, where the server keeps keywords). IMAP has no due
date: the worker keeps them, by Message-ID (uids change when an email moves). A star taken off anywhere (Outlook, a
phone) drops the due date the next time the list is read.

On the due day, at REMIND_HOUR (the worker's TZ), the devices that get the notifications of that mailbox get one.
"""
import datetime
import logging
import os

import inbox

log = logging.getLogger('worker')

REMIND_HOUR = 9
PER_FOLDER = 200                # the newest starred emails of each folder
SKIP = ('trash', 'junk')
TEXTS = {'it': {'title': 'Da fare oggi', 'more': 'e altre {n} cose da fare'},
         'en': {'title': 'To do today', 'more': 'and {n} more things to do'}}

SCHEMA = '''
CREATE TABLE IF NOT EXISTS task (account TEXT NOT NULL, message_id TEXT NOT NULL, due TEXT NOT NULL DEFAULT '',
    subject TEXT NOT NULL DEFAULT '', reminded INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (account, message_id));
'''


def init(conn):
    conn.executescript(SCHEMA)


def _day(value):
    value = str(value or '').strip()
    if value:
        datetime.date.fromisoformat(value)              # ValueError when it is not a day
    return value


def key(message_id, folder, uid):
    """How a due date finds its email: the Message-ID, else (an email without one) its folder and uid"""
    return message_id or f'uid:{folder}:{uid}'


def _session(service, connect, account):
    acc = next((a for a in service.accounts() if a['user'] == account), None)
    return connect(acc) if acc and connect else None


def _logout(imap):
    try:
        imap.logout()
    except Exception:
        pass


def handle_list(service, data, connect, parse, categories):
    """{accounts} → {messages: [row + due], failed}: the starred emails, those due first"""
    from concurrent.futures import ThreadPoolExecutor
    asked = [str(a) for a in (data.get('accounts') or [])][:20]
    accounts = {a['user']: a for a in service.accounts()}
    targets = [(name, service.watched(name)) for name in asked if service.watched(name) in accounts]

    def one(target):
        name, account = target
        try:
            imap = connect(accounts[account])
        except Exception as e:
            log.warning('%s: to do: %s: %s', name, type(e).__name__, e)
            return name, account, None
        try:
            return name, account, inbox.search_mailbox(imap, None, parse, categories, criteria=['FLAGGED'], skip=SKIP,
                                                       per_folder=PER_FOLDER)
        except Exception as e:
            log.warning('%s: to do: %s: %s', name, type(e).__name__, e)
            return name, account, None
        finally:
            _logout(imap)
    messages, failed = [], []
    with ThreadPoolExecutor(max_workers=max(1, min(8, len(targets) or 1))) as pool:
        results = list(pool.map(one, targets))
    with service.conn() as c:
        init(c)
        for name, account, rows in results:
            if rows is None:
                failed.append(name)
                continue
            dues = {r[0]: r[1] for r in c.execute('SELECT message_id, due FROM task WHERE account = ?', (account,))}
            here = {key(r['message_id'], r['folder'], r['uid']) for r in rows}
            # the star went away elsewhere: so does the due date
            gone = [m for m in dues if m not in here]
            c.executemany('DELETE FROM task WHERE account = ? AND message_id = ?', [(account, m) for m in gone])
            messages += [dict(r, account=name, at=int(r['at']), due=dues.get(key(r['message_id'], r['folder'], r['uid']), ''))
                         for r in rows]
    # due first (the earliest on top), then the others newest first
    messages.sort(key=lambda m: (0, m['due'], -m['at']) if m['due'] else (1, '', -m['at']))
    return 200, {'messages': messages, 'failed': failed}


def handle_set(service, data, connect):
    """{account, folder, uid, due ('' = none), subject}: the email gets the star and that due date"""
    account = service.watched(data.get('account'))
    source = inbox._imap_name(str(data.get('folder') or 'INBOX'))
    try:
        uid, due = int(data.get('uid')), _day(data.get('due'))
    except (TypeError, ValueError):
        return 400, {'error': 'invalid'}
    if not account:
        return 404, {'error': 'not_watched'}
    if uid < 1 or not source:
        return 400, {'error': 'invalid'}
    try:
        imap = _session(service, connect, account)
        if not imap:
            return 404, {'error': 'not_watched'}
    except Exception as e:
        log.warning('%s: due date: %s: %s', account, type(e).__name__, e)
        return 502, {'error': 'imap'}
    try:
        if imap.select(source)[0] != 'OK':
            return 502, {'error': 'imap'}
        import later
        mid = key(later._message_ids(imap, [uid]).get(uid), str(data.get('folder') or 'INBOX'), uid)
        if imap.uid('STORE', str(uid), '+FLAGS', '(\\Flagged)')[0] != 'OK':
            return 502, {'error': 'imap'}
        try:
            imap.uid('STORE', str(uid), '-FLAGS', '($Completed)')     # something to do again
        except Exception:
            pass
        now = datetime.datetime.now()
        # already past the reminder of that day: no notification for it
        reminded = 1 if due and (due < now.date().isoformat() or (due == now.date().isoformat() and now.hour >= REMIND_HOUR)) else 0
        with service.conn() as c:
            init(c)
            c.execute('INSERT INTO task (account, message_id, due, subject, reminded) VALUES (?,?,?,?,?) '
                      'ON CONFLICT (account, message_id) DO UPDATE SET due = excluded.due, subject = excluded.subject, '
                      'reminded = excluded.reminded', (account, mid, due, str(data.get('subject') or '')[:300], reminded))
            # the index of "All mailboxes" shows the star at once
            if source == '"INBOX"':
                c.execute("UPDATE inbox SET flagged = 1 WHERE account = ? AND uid = ? AND role = 'inbox'", (account, uid))
        return 200, {'ok': True, 'message_id': mid, 'due': due}
    except Exception as e:
        log.warning('%s: due date: %s: %s', account, type(e).__name__, e)
        return 502, {'error': 'imap'}
    finally:
        _logout(imap)


def handle_done(service, data, connect):
    """{account, folder, uid}: done: the star goes, $Completed comes (when the server keeps keywords)"""
    account = service.watched(data.get('account'))
    source = inbox._imap_name(str(data.get('folder') or 'INBOX'))
    try:
        uid = int(data.get('uid'))
    except (TypeError, ValueError):
        uid = 0
    if not account:
        return 404, {'error': 'not_watched'}
    if uid < 1 or not source:
        return 400, {'error': 'invalid'}
    try:
        imap = _session(service, connect, account)
        if not imap:
            return 404, {'error': 'not_watched'}
    except Exception as e:
        log.warning('%s: done: %s: %s', account, type(e).__name__, e)
        return 502, {'error': 'imap'}
    try:
        if imap.select(source)[0] != 'OK':
            return 502, {'error': 'imap'}
        import later
        mid = key(later._message_ids(imap, [uid]).get(uid), str(data.get('folder') or 'INBOX'), uid)
        if imap.uid('STORE', str(uid), '-FLAGS', '(\\Flagged)')[0] != 'OK':
            return 502, {'error': 'imap'}
        try:
            imap.uid('STORE', str(uid), '+FLAGS', '($Completed)')
        except Exception:
            pass                                            # no keywords on this server: the star going is enough
        with service.conn() as c:
            init(c)
            c.execute('DELETE FROM task WHERE account = ? AND message_id = ?', (account, mid))
            if source == '"INBOX"':
                c.execute("UPDATE inbox SET flagged = 0 WHERE account = ? AND uid = ? AND role = 'inbox'", (account, uid))
        return 200, {'ok': True}
    except Exception as e:
        log.warning('%s: done: %s: %s', account, type(e).__name__, e)
        return 502, {'error': 'imap'}
    finally:
        _logout(imap)


def handle_due(service, data):
    """{accounts} → {due: n}: what is due today or before (the number next to "Da fare"), {dues: {message_id: due}}"""
    names = [str(a) for a in (data.get('accounts') or [])][:20]
    watched = [service.watched(a) for a in names]
    watched = [w for w in watched if w]
    today = datetime.date.today().isoformat()
    with service.conn() as c:
        init(c)
        if not watched:
            return 200, {'due': 0, 'dues': {}}
        marks = ','.join('?' * len(watched))
        rows = c.execute(f"SELECT message_id, due FROM task WHERE account IN ({marks}) AND due != ''", watched).fetchall()
    return 200, {'due': sum(1 for r in rows if r[1] <= today), 'dues': {r[0]: r[1] for r in rows}}


def remind(conn, data_dir, now=None, send=None):
    """The due day's notification, at REMIND_HOUR: one per device, naming what is due in all its mailboxes
    (a device that gets the notifications of several mailboxes gets one, not one each). Returns how many went."""
    import push
    from urllib.parse import quote
    init(conn)
    now = now or datetime.datetime.now()
    if now.hour < REMIND_HOUR:
        return 0
    today = now.date().isoformat()
    due = {}
    for account, subject in conn.execute("SELECT account, subject FROM task WHERE reminded = 0 AND due != '' AND due <= ? "
                                         "ORDER BY due, account", (today,)):
        due.setdefault(account, []).append(subject)
    if not due:
        return 0
    if push.plugin_url():
        # the devices are Quokka's (push-notifications plugin): one message per mailbox, through it
        t = TEXTS.get(os.environ.get('QUOKKA_LANGUAGE', 'it')[:2], TEXTS['it'])
        sent = 0
        for account, subjects in due.items():
            body = (subjects[0] or '…') + (', ' + t['more'].format(n=len(subjects) - 1) if len(subjects) > 1 else '')
            data = {'title': t['title'], 'body': body, 'tag': 'tasks', 'icon': 'quokka-icon.png',
                    'url': f'?quokka-account={quote(account)}&quokka-tasks=1#/mailbox/INBOX'}
            if (send or push.via_quokka)(account, data):
                sent += 1
                conn.execute("UPDATE task SET reminded = 1 WHERE account = ? AND due != '' AND due <= ?", (account, today))
        conn.commit()
        return sent
    devices = {}
    for s in conn.execute('SELECT * FROM push_sub WHERE account IN (%s) ORDER BY at' % ','.join('?' * len(due)), list(due)):
        devices.setdefault(s['endpoint'], []).append(s)
    sent = 0
    for subs in devices.values():
        s, accounts = subs[0], [x['account'] for x in subs]
        subjects = [x for a in accounts for x in due[a]]
        t = TEXTS.get(s['lang'], TEXTS['it'])
        body = subjects[0] or '…'
        if len(subjects) > 1:
            body += ', ' + t['more'].format(n=len(subjects) - 1)
        base = s['url'].split('#')[0].split('?')[0]
        which = f'quokka-account={quote(accounts[0])}&' if len(accounts) == 1 else ''
        data = {'title': t['title'], 'body': body, 'url': f'{base}?{which}quokka-tasks=1#/mailbox/INBOX',
                'tag': 'tasks', 'icon': base + 'quokka-icon.png'}
        sent += push._deliver(conn, data_dir, s, data, send or push._webpush)
    for account in due:
        conn.execute("UPDATE task SET reminded = 1 WHERE account = ? AND due != '' AND due <= ?", (account, today))
    conn.commit()
    return sent
