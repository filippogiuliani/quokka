"""Merge: a mailbox folded into the person's main one (Quokka, Settings → Accounts: "Merge into the main mailbox").

Every round, before the mailbox's own round: each email that arrived in its INBOX after merging was turned on is
copied into the INBOX of the main mailbox (same date, same read/starred/answered state, same keywords, plus the
keyword "mailbox:<address>": Quokka shows it as the name of the mailbox it came from), checked there, and only then
removed from this one. The emails that were there before stay, unless the person asks to move them too: then they go
the same way, a batch per round.

An email already in the main INBOX (same Message-ID: sent to both addresses, or a round cut short after the copy) is
not copied again: only removed here. Once merged, the mailbox's own rules no longer see its new emails: the main
mailbox's rules, categories and notifications apply to them there."""
import email.parser
import logging
import re

import inbox

log = logging.getLogger('worker')

SCHEMA = '''
CREATE TABLE IF NOT EXISTS merge (
    account TEXT PRIMARY KEY, into_box TEXT NOT NULL,
    uidvalidity INTEGER, since_uid INTEGER,          -- what was there when merging was turned on: the "old" emails
    old INTEGER NOT NULL DEFAULT 0, old_left INTEGER NOT NULL DEFAULT 0,
    moved INTEGER NOT NULL DEFAULT 0, error TEXT NOT NULL DEFAULT '',
    at TEXT NOT NULL DEFAULT (datetime('now')));
'''
BATCH = 50                      # emails per round (new or old): a big mailbox moves over several rounds
KEEP = {'\\seen', '\\answered', '\\flagged', '\\draft'}


def init(conn):
    conn.executescript(SCHEMA)


def keyword(account):
    """The keyword of the mailbox an email came from: an IMAP atom (no spaces, brackets, quotes…)"""
    return 'mailbox:' + re.sub(r'[^a-z0-9@._+-]', '-', account.strip().lower())


def of(conn, account):
    return conn.execute('SELECT * FROM merge WHERE lower(account) = lower(?)', (account,)).fetchone()


def _uids(imap, criteria='ALL'):
    typ, data = imap.uid('SEARCH', None, criteria)
    if typ != 'OK':
        raise RuntimeError(f'SEARCH: {data}')
    return sorted(int(u) for u in ((data or [b''])[0] or b'').split())


def _message_id(raw):
    head = raw.split(b'\r\n\r\n', 1)[0].split(b'\n\n', 1)[0]
    value = email.parser.BytesHeaderParser().parsebytes(head + b'\r\n\r\n').get('Message-ID', '')
    m = re.search(r'<[^<>\s"\\]{1,500}>', str(value))
    return m.group(0) if m else ''


def _there(dst, mid):
    return bool(mid) and bool(_uids(dst, f'HEADER Message-ID "{mid}"'))


def _fetch(src, uid):
    """(raw email, flags as written, INTERNALDATE) or None when it is gone"""
    typ, data = src.uid('FETCH', str(uid), '(FLAGS INTERNALDATE BODY.PEEK[])')
    parts = [d for d in data or [] if isinstance(d, tuple)]
    if typ != 'OK' or not parts:
        return None
    meta = b' '.join(p[0] for p in parts) + b' ' + b' '.join(d for d in data if isinstance(d, bytes))
    m = re.search(rb'FLAGS \(([^)]*)\)', meta)
    flags = [f.decode('utf-8', 'replace') for f in (m.group(1).split() if m else [])]
    d = re.search(rb'INTERNALDATE "([^"]+)"', meta)
    return parts[0][1], flags, ('"' + d.group(1).decode() + '"') if d else None


def copy_one(src, dst, uid, mark):
    """One email of src's selected INBOX into dst's INBOX (selected). True when it is there (so it can go from src)."""
    got = _fetch(src, uid)
    if not got:
        return False
    raw, flags, date = got
    mid = _message_id(raw)
    if _there(dst, mid):
        return True
    keep = [f for f in flags if f.lower() in KEEP or not f.startswith('\\')]
    for flags_now in (keep + [mark], [f for f in keep if f.startswith('\\')]):
        # a server that keeps no keywords of its own refuses them: then only the usual flags
        typ, data = dst.append('INBOX', '(' + ' '.join(flags_now) + ')', date, raw)
        if typ == 'OK':
            break
        log.info('append refused (%s), trying with fewer flags', data)
    else:
        return False
    return not mid or _there(dst, mid)


def run(conn, account, src, open_main):
    """The round of a merged mailbox: src is its IMAP session, open_main() opens the main mailbox's (only when
    something is to be moved). Returns how many emails went over."""
    row = of(conn, account)
    if not row:
        return 0
    typ, data = src.select('INBOX')
    if typ != 'OK':
        raise RuntimeError(f'INBOX: {data}')
    uidvalidity = int(src.response('UIDVALIDITY')[1][0])
    present = _uids(src)
    since = row['since_uid']
    if since is None or row['uidvalidity'] != uidvalidity:
        # just turned on (or the mailbox was rebuilt): what is there now is "old"
        since = max(present, default=0)
        conn.execute('UPDATE merge SET uidvalidity = ?, since_uid = ? WHERE account = ?', (uidvalidity, since, row['account']))
    new = [u for u in present if u > since]
    old = [u for u in present if u <= since]
    todo = new[:BATCH] + (old[:max(0, BATCH - len(new))] if row['old'] else [])
    done = []
    if todo:
        dst = open_main()
        try:
            typ, data = dst.select('INBOX')
            if typ != 'OK':
                raise RuntimeError(f'INBOX of {row["into_box"]}: {data}')
            mark = keyword(account)
            for uid in todo:
                if copy_one(src, dst, uid, mark):
                    done.append(uid)
                else:
                    log.warning('%s: email %s not copied into %s: left where it is', account, uid, row['into_box'])
        finally:
            try:
                dst.logout()
            except Exception:
                pass
        # only what is certainly in the main mailbox goes from here
        if done and not inbox.expunge_only(src, ','.join(map(str, done))):
            raise RuntimeError('copied, but not removed (next round: found there, only removed)')
    gone = set(done)
    left = len([u for u in old if u not in gone])
    old_mode = row['old'] if left else 0                  # all the old ones moved: done with that
    conn.execute('UPDATE merge SET old = ?, old_left = ?, moved = moved + ?, error = ? WHERE account = ?',
                 (old_mode, left, len(done), '', row['account']))
    conn.commit()
    return len(done)


def failed(conn, account, why):
    conn.execute('UPDATE merge SET error = ? WHERE lower(account) = lower(?)', (str(why)[:300], account))
    conn.commit()


# ---------- what Quokka asks (push.py) ----------

def _status(row):
    if not row:
        return {'into': '', 'old': False, 'old_left': 0, 'moved': 0, 'error': '', 'started': False}
    return {'into': row['into_box'], 'old': bool(row['old']), 'old_left': row['old_left'], 'moved': row['moved'],
            'error': row['error'], 'started': row['since_uid'] is not None}


def handle(service, path, data):
    """/merge {account} → status; /merge-set {account, into ('' = separate again), old}; /merge-old {account}"""
    account = service.watched(data.get('account'))
    if not account:
        return 404, {'error': 'not_watched'}
    with service.conn() as c:
        init(c)
        row = of(c, account)
        if path == '/merge-set':
            into = str(data.get('into') or '').strip()
            if not into:
                c.execute('DELETE FROM merge WHERE account = ?', (row['account'],)) if row else None
                return 200, _status(None)
            target = service.watched(into)
            if not target:
                return 404, {'error': 'not_watched', 'field': 'into'}
            if target.lower() == account.lower():
                return 400, {'error': 'same'}
            # never a chain: the main one is not merged elsewhere, this one does not receive others
            if of(c, target) or c.execute('SELECT 1 FROM merge WHERE lower(into_box) = lower(?)', (account,)).fetchone():
                return 400, {'error': 'chain'}
            if row:
                c.execute('UPDATE merge SET into_box = ?, old = ? WHERE account = ?',
                          (target, 1 if data.get('old') else row['old'], row['account']))
            else:
                c.execute('INSERT INTO merge (account, into_box, old) VALUES (?, ?, ?)', (account, target, 1 if data.get('old') else 0))
        elif path == '/merge-old':
            if not row:
                return 400, {'error': 'not_merged'}
            c.execute('UPDATE merge SET old = 1 WHERE account = ?', (row['account'],))
        return 200, _status(of(c, account))
