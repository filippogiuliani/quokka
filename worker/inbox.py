"""All the mailboxes in one list: an index of every mailbox's INBOX and system folders (Sent, Drafts, Trash, Spam,
Archive), for Quokka's "All mailboxes": one Trash for all the mailboxes, one Sent…

The worker already reads each mailbox every round: what it sees of INBOX (sender, subject, the start of the text,
read or not, starred, category) is kept here for the last INDEX_DAYS days, so Quokka can show the emails of all of
a person's mailboxes together without signing in to each one at every look. Each round also brings the index up to
date with what changed in the mailbox (read elsewhere, moved, deleted), and fills in what it does not have yet,
newest first, a few at a time.

Quokka asks over the same signed internal service as the notifications (push.py):

  POST /inbox {accounts, role?, category?, unseen?, attachment?, text?, offset?, limit?}
        role: inbox (default) | sent | drafts | trash | junk | archive
        → {messages: [... with their folder], unread: {account: n} (INBOX), unread_here: n (that role), more,
           missing: [not read by the worker], pending: [not indexed yet]}
  POST /search {accounts, text}  every folder of every mailbox, at any date, on the mail servers themselves (as Outlook
        searches): → {messages: [... with their folder and its role], failed: [mailboxes that did not answer]}
  POST /folders {account}   that mailbox's folders read again at once (after Quokka created, renamed or deleted one)
  POST /act   {account, role? | in?, uids, action, folder?}   in: the folder by its name (a result of /search)
        action: seen | unseen | flag | unflag (on the server and in the index), opened (the index only: Quokka marks
        it read itself when it opens it), archive | trash (moved to `folder`, else the server's special-use folder)

Quokka only ever passes the mailboxes of the person signed in (main and added accounts).

The system folders are found by their special-use flag (RFC 6154), else by the usual names, and only read
(EXAMINE): nothing in them is ever changed but by Quokka's actions.

Settings: INDEX_DAYS (60)."""
import email.utils
import logging
import os
import re
import sqlite3
import time

log = logging.getLogger('worker.inbox')
DAYS = int(os.environ.get('INDEX_DAYS', '60'))
BACKFILL = 150                  # emails not in the index yet, per mailbox per round (the newest first)
PREVIEW = 200                   # characters of text under the subject
MAX_LIMIT = 100
MAX_UIDS = 500

ROLES = ('inbox', 'sent', 'drafts', 'trash', 'junk', 'archive')
SCHEMA = '''
CREATE TABLE IF NOT EXISTS inbox (account TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'inbox', uid INTEGER NOT NULL,
    at REAL NOT NULL, sender TEXT NOT NULL, address TEXT NOT NULL, subject TEXT NOT NULL, preview TEXT NOT NULL,
    seen INTEGER NOT NULL DEFAULT 0, flagged INTEGER NOT NULL DEFAULT 0, category TEXT NOT NULL DEFAULT '',
    attachment INTEGER NOT NULL DEFAULT 0, signed INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (account, role, uid));
CREATE INDEX IF NOT EXISTS inbox_at ON inbox (role, at DESC);
CREATE TABLE IF NOT EXISTS inbox_state (account TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'inbox',
    uidvalidity INTEGER NOT NULL, folder TEXT NOT NULL DEFAULT 'INBOX', raw TEXT NOT NULL DEFAULT 'INBOX',
    at TEXT NOT NULL DEFAULT (datetime('now')), PRIMARY KEY (account, role));
CREATE TABLE IF NOT EXISTS folders (account TEXT NOT NULL, pos INTEGER NOT NULL, name TEXT NOT NULL,
    delim TEXT NOT NULL DEFAULT '', role TEXT NOT NULL DEFAULT '', unseen INTEGER, selectable INTEGER NOT NULL DEFAULT 1,
    PRIMARY KEY (account, pos));
'''


def init(conn):
    # an index of INBOX alone (before the system folders): made again, it fills itself in the next rounds
    cols = {r[1] for r in conn.execute('PRAGMA table_info(inbox)')}
    if cols and 'role' not in cols:
        conn.executescript('DROP TABLE IF EXISTS inbox; DROP TABLE IF EXISTS inbox_state;')
    conn.executescript(SCHEMA)


# ---------- keeping it up to date (from the worker's round) ----------

def _category(flags, categories):
    return next((f for f in sorted(flags or ()) if f in categories), '')


def add(conn, account, uid, raw, mail, flags, categories, role='inbox'):
    """An email of a folder into the index. raw: its headers and the start of its text; mail: classify.Email."""
    f = fields(raw, mail, flags, categories)
    conn.execute('INSERT OR REPLACE INTO inbox (account, role, uid, at, sender, address, subject, preview, seen, flagged, '
                 'category, attachment, signed) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
                 (account, role, uid, f['at'], f['from'], f['address'], f['subject'], f['preview'], int(f['seen']),
                  int(f['flagged']), f['category'], int(f['attachment']), int(f['signed'])))


def fields(raw, mail, flags, categories):
    """What the list shows of an email: raw (headers and the start of its text), mail (classify.Email), its flags"""
    head = raw.split(b'\r\n\r\n', 1)[0] if b'\r\n\r\n' in raw else raw.split(b'\n\n', 1)[0]
    head_l = head.lower()
    date = re.search(rb'^date:[ \t]*(.+(?:\r?\n[ \t].+)*)', head, re.I | re.M)
    try:
        at = email.utils.parsedate_to_datetime(date.group(1).decode('ascii', 'replace').strip()).timestamp() if date else time.time()
    except (TypeError, ValueError, IndexError):
        at = time.time()
    name, addr = email.utils.parseaddr(mail.sender)
    ctype = re.search(rb'^content-type:[ \t]*([^;\r\n]+)', head_l, re.M)
    attachment = bool(ctype and ctype.group(1).strip() == b'multipart/mixed')
    flags = flags or set()
    return {'at': min(at, time.time() + 86400), 'from': (name or addr or mail.sender)[:200], 'address': addr[:200],
            'subject': mail.subject[:300], 'preview': ' '.join(mail.text.split())[:PREVIEW], 'seen': '\\seen' in flags,
            'flagged': '\\flagged' in flags, 'category': _category(flags, categories), 'attachment': attachment,
            'signed': b'dkim=pass' in head_l}


def sync(conn, account, uidvalidity, box, parse, categories, role='inbox', folder='INBOX', raw='INBOX'):
    """After a round: the index of this folder (selected in `box`) as it is now (read, starred, category, gone), plus
    up to BACKFILL emails it does not have yet. parse: raw → classify.Email. folder: its name as people read it
    (UTF-8), raw: as IMAP writes it."""
    row = conn.execute('SELECT uidvalidity FROM inbox_state WHERE account = ? AND role = ?', (account, role)).fetchone()
    if row and row[0] != uidvalidity:                 # the folder was rebuilt (or is another one): other emails now
        conn.execute('DELETE FROM inbox WHERE account = ? AND role = ?', (account, role))
    conn.execute("INSERT INTO inbox_state (account, role, uidvalidity, folder, raw) VALUES (?, ?, ?, ?, ?) "
                 "ON CONFLICT (account, role) DO UPDATE SET uidvalidity = excluded.uidvalidity, folder = excluded.folder, "
                 "raw = excluded.raw, at = datetime('now')", (account, role, uidvalidity, folder, raw))
    now = set(box.uids_since(DAYS))
    known = {r[0] for r in conn.execute('SELECT uid FROM inbox WHERE account = ? AND role = ?', (account, role))}
    gone = known - now
    for uid in gone:
        conn.execute('DELETE FROM inbox WHERE account = ? AND role = ? AND uid = ?', (account, role, uid))
    kept = sorted(known & now)
    if kept:
        for uid, flags in box.flags(kept).items():
            conn.execute('UPDATE inbox SET seen = ?, flagged = ?, category = ? WHERE account = ? AND role = ? AND uid = ?',
                         (int('\\seen' in flags), int('\\flagged' in flags), _category(flags, categories), account, role, uid))
    added = 0
    for uid in sorted(now - known, reverse=True)[:BACKFILL]:
        raw_mail, flags = box.fetch(uid)
        if raw_mail is not None:
            add(conn, account, uid, raw_mail, parse(raw_mail), flags, categories, role)
            added += 1
    return added, len(gone)


def sync_folders(conn, account, imap, box, parse, categories):
    """The system folders of a mailbox (after its INBOX): each one examined (read only) and its index brought up to
    date; a folder that is gone leaves the index. box: a Mailbox on that IMAP session (it reads what is selected)."""
    found = system_folders(imap)
    try:
        save_folders(conn, account, folder_tree(imap, found))
    except Exception as e:                     # the column of other mailboxes waits; the index goes on
        log.warning('%s: the folders: %s: %s', account, type(e).__name__, e)
    for role, (raw, name) in found.items():
        if role == 'inbox':
            continue
        typ, _ = imap.select(raw, readonly=True)
        if typ != 'OK':
            continue
        uidvalidity = int(imap.response('UIDVALIDITY')[1][0])
        sync(conn, account, uidvalidity, box, parse, categories, role, name, raw)
    for (role,) in conn.execute('SELECT role FROM inbox_state WHERE account = ? AND role != ?', (account, 'inbox')).fetchall():
        if role not in found:
            conn.execute('DELETE FROM inbox WHERE account = ? AND role = ?', (account, role))
            conn.execute('DELETE FROM inbox_state WHERE account = ? AND role = ?', (account, role))


FOLDERS_MAX = 300
ROLE_ORDER = ('inbox', 'sent', 'drafts', 'junk', 'trash', 'archive')     # as Quokka shows them (systemFoldersNames)


def _unquote(name):
    return name[1:-1].replace('\\"', '"').replace('\\\\', '\\') if name.startswith('"') else name


def folder_tree(imap, roles):
    """The folders people see of a mailbox, for Quokka's column (Outlook's way: every mailbox and its folders):
    [{name (as people read it), delim, role, unseen (None: not asked), selectable}], INBOX and the system folders
    first, then the others as a tree. Only the subscribed ones (all, if the server keeps no subscriptions), and
    the parents they need."""
    typ, data = imap.list()
    every = []                                  # (flags, delimiter, raw name)
    for line in data or []:
        line = line[0] if isinstance(line, tuple) else line
        m = _LIST_DELIM.match(line or b'')
        if m:
            every.append(({f.lower() for f in m.group('flags').decode('ascii', 'replace').split()},
                          (m.group('delim') or b'').decode('ascii', 'replace').replace('\\\\', '\\'),
                          m.group('name').decode('utf-8', 'replace').strip()))
    subscribed = None
    try:
        typ, sub = imap.lsub()
        if typ == 'OK':
            names = set()
            for line in sub or []:
                line = line[0] if isinstance(line, tuple) else line
                m = _LIST_DELIM.match(line or b'')
                if m:
                    names.add(_utf7_decode(_unquote(m.group('name').decode('utf-8', 'replace').strip())))
            subscribed = names or None
    except Exception:
        pass
    role_of = {name.lower() if raw == 'INBOX' else name: role for role, (raw, name) in roles.items()}
    by_name, keep = {}, set()
    for flags, delim, raw in every:
        name = _utf7_decode(_unquote(raw))
        if name.upper() == 'INBOX':
            name = 'INBOX'
        role = role_of.get(name.lower() if name == 'INBOX' else name, '')
        selectable = not ({'\\noselect', '\\nonexistent'} & flags)
        by_name[name] = {'name': name, 'delim': delim, 'role': role, 'unseen': None, 'selectable': selectable, 'raw': raw}
        if role or (selectable and (subscribed is None or name in subscribed)):
            keep.add(name)
    for name in list(keep):                     # the parents a kept folder needs, even if not subscribed
        delim = by_name[name]['delim']
        parts = name.split(delim) if delim else [name]
        for i in range(1, len(parts)):
            parent = delim.join(parts[:i])
            if parent not in by_name:
                by_name[parent] = {'name': parent, 'delim': delim, 'role': '', 'unseen': None, 'selectable': False, 'raw': ''}
            keep.add(parent)
    if 'INBOX' not in by_name:
        by_name['INBOX'] = {'name': 'INBOX', 'delim': '', 'role': 'inbox', 'unseen': None, 'selectable': True, 'raw': 'INBOX'}
    keep.add('INBOX')
    by_name['INBOX']['role'] = 'inbox'

    def order(f):
        role = f['role']
        if role in ROLE_ORDER:
            return (0, ROLE_ORDER.index(role), [])
        parts = f['name'].split(f['delim']) if f['delim'] else [f['name']]
        return (1, 0, [p.casefold() for p in parts])
    out = sorted((by_name[n] for n in keep), key=order)[:FOLDERS_MAX]
    for f in out:
        raw = f.pop('raw')
        if f['selectable'] and raw:
            try:
                typ, st = imap.status(raw if raw.startswith('"') else _quote(raw), '(UNSEEN)')
                m = re.search(rb'UNSEEN (\d+)', (st or [b''])[0] or b'') if typ == 'OK' else None
                f['unseen'] = int(m.group(1)) if m else None
            except Exception:
                f['unseen'] = None
    return out


def save_folders(conn, account, folders):
    conn.execute('DELETE FROM folders WHERE account = ?', (account,))
    conn.executemany('INSERT INTO folders (account, pos, name, delim, role, unseen, selectable) VALUES (?, ?, ?, ?, ?, ?, ?)',
                     [(account, i, f['name'], f['delim'], f['role'], f['unseen'], int(f['selectable']))
                      for i, f in enumerate(folders)])


def folders_of(conn, accounts):
    """{account: [{name, delim, role, unseen, selectable}]} as the last round saw them"""
    out = {}
    if accounts:
        marks = ','.join('?' * len(accounts))
        for r in conn.execute(f'SELECT * FROM folders WHERE account IN ({marks}) ORDER BY account, pos', list(accounts)):
            out.setdefault(r['account'], []).append({'name': r['name'], 'delim': r['delim'], 'role': r['role'],
                                                     'unseen': r['unseen'], 'selectable': bool(r['selectable'])})
    return out


# ---------- what Quokka asks ----------

def listing(conn, accounts, category='', unseen=False, attachment=False, text='', offset=0, limit=50, role='inbox'):
    """The emails of these mailboxes in one folder role (as the index writes them), newest first; the unread of each
    mailbox's INBOX (for the column) and of this role."""
    if not accounts:
        return [], {}, False, 0
    marks = ','.join('?' * len(accounts))
    where, args = [f'i.account IN ({marks})', 'i.role = ?'], list(accounts) + [role]
    if category:
        where.append('i.category = ?')
        args.append(category)
    if unseen:
        where.append('i.seen = 0')
    if attachment:
        where.append('i.attachment = 1')
    for word in text.split()[:5]:
        like = '%' + word.replace('\\', '\\\\').replace('%', '\\%').replace('_', '\\_') + '%'
        where.append("(i.sender LIKE ? ESCAPE '\\' OR i.address LIKE ? ESCAPE '\\' OR i.subject LIKE ? ESCAPE '\\' "
                     "OR i.preview LIKE ? ESCAPE '\\')")
        args += [like] * 4
    limit = max(1, min(int(limit), MAX_LIMIT))
    rows = conn.execute(f"SELECT i.*, s.folder FROM inbox i LEFT JOIN inbox_state s ON s.account = i.account AND s.role = i.role "
                        f"WHERE {' AND '.join(where)} ORDER BY i.at DESC, i.uid DESC LIMIT ? OFFSET ?",
                        args + [limit + 1, max(0, int(offset))]).fetchall()
    unread = {r[0]: r[1] for r in conn.execute(
        f"SELECT account, COUNT(*) FROM inbox WHERE account IN ({marks}) AND role = 'inbox' AND seen = 0 GROUP BY account",
        list(accounts))}
    here = conn.execute(f'SELECT COUNT(*) FROM inbox WHERE account IN ({marks}) AND role = ? AND seen = 0',
                        list(accounts) + [role]).fetchone()[0]
    return rows[:limit], unread, len(rows) > limit, here


def handle_list(service, data):
    asked = [str(a) for a in (data.get('accounts') or [])][:20]
    watched = {a: service.watched(a) for a in asked}             # as Quokka writes it → as the worker does
    back = {v: k for k, v in watched.items() if v}
    role = str(data.get('role') or 'inbox')
    if role not in ROLES:
        return 400, {'error': 'invalid role'}
    with service.conn() as c:
        init(c)
        indexed = {r[0] for r in c.execute("SELECT account FROM inbox_state WHERE role = 'inbox'")}
        rows, unread, more, here = listing(
            c, list(back), category=str(data.get('category') or '')[:30], unseen=bool(data.get('unseen')),
            attachment=bool(data.get('attachment')), text=str(data.get('text') or '')[:200],
            offset=_int(data.get('offset'), 0), limit=_int(data.get('limit'), 50), role=role)
        folders = folders_of(c, list(back)) if data.get('folders') else {}
    return 200, {
        'folders': {back[a]: f for a, f in folders.items()},
        'messages': [{'account': back[r['account']], 'uid': r['uid'], 'at': int(r['at']), 'from': r['sender'],
                      'address': r['address'], 'subject': r['subject'], 'preview': r['preview'], 'seen': bool(r['seen']),
                      'flagged': bool(r['flagged']), 'category': r['category'], 'attachment': bool(r['attachment']),
                      'signed': bool(r['signed']), 'role': r['role'], 'folder': r['folder'] or 'INBOX'} for r in rows],
        'unread': {back[a]: n for a, n in unread.items()},
        'unread_here': here,
        'more': more,
        'missing': [a for a in asked if not watched[a]],
        'pending': [a for a in asked if watched[a] and watched[a] not in indexed],
    }


def handle_refresh(service, data, connect):
    """POST /folders {account}: the folder tree of one mailbox read again at once (Quokka changed its folders),
    without waiting for the next round; → {folders}"""
    account = service.watched(data.get('account'))
    acc = next((a for a in service.accounts() if a['user'] == account), None) if account else None
    if not acc or connect is None:
        return 404, {'error': 'not_watched'}
    try:
        imap = connect(acc)
    except Exception as e:
        log.warning('%s: %s: %s', account, type(e).__name__, e)
        return 502, {'error': 'imap'}
    try:
        tree = folder_tree(imap, system_folders(imap))
    except Exception as e:
        log.warning('%s: the folders: %s: %s', account, type(e).__name__, e)
        return 502, {'error': 'imap'}
    finally:
        try:
            imap.logout()
        except Exception:
            pass
    with service.conn() as c:
        init(c)
        save_folders(c, account, tree)
    return 200, {'folders': tree}


def _int(value, default):
    try:
        return int(value)
    except (TypeError, ValueError):
        return default


FLAG_ACTIONS = {'seen': ('+FLAGS', '\\Seen', 'seen', 1), 'unseen': ('-FLAGS', '\\Seen', 'seen', 0),
                'flag': ('+FLAGS', '\\Flagged', 'flagged', 1), 'unflag': ('-FLAGS', '\\Flagged', 'flagged', 0)}
# the usual names, as Quokka knows them too (dev/Model/FolderCollection.js ROLE_NAMES)
SPECIAL = {'trash': ('\\trash', ('trash', 'cestino', 'deleted', 'deleted items', 'deleted messages', 'bin', 'posta eliminata',
                                  'elementi eliminati', 'inbox.trash', 'inbox.cestino')),
           'archive': ('\\archive', ('archive', 'archives', 'archivio', 'inbox.archive', 'inbox.archivio'))}
ROLE_FOLDERS = dict(SPECIAL, **{
    'sent': ('\\sent', ('sent', 'sent items', 'sent messages', 'sent mail', 'inviata', 'inviate', 'posta inviata', 'inviati',
                         'elementi inviati', 'messaggi inviati',
                         'inbox.sent', 'inbox.inviata', 'inbox.posta inviata')),
    'drafts': ('\\drafts', ('drafts', 'draft', 'bozze', 'bozza', 'inbox.drafts', 'inbox.bozze')),
    'junk': ('\\junk', ('junk', 'spam', 'posta indesiderata', 'indesiderata', 'junk e-mail', 'junk email', 'bulk mail',
                         'inbox.spam', 'inbox.junk')),
})


def handle_act(service, data, connect):
    """One action on emails of one mailbox. The IMAP part runs outside the service's lock (it takes a moment)."""
    account = service.watched(data.get('account'))
    action = str(data.get('action') or '')
    role = str(data.get('role') or ('' if data.get('in') else 'inbox'))
    named = _imap_name(str(data.get('in') or '')) if not role else ''     # a folder by its name: a search result
    try:
        uids = sorted({int(u) for u in (data.get('uids') or [])[:MAX_UIDS] if int(u) > 0})
    except (TypeError, ValueError):
        uids = []
    if not account:
        return 404, {'error': 'not_watched'}
    if not uids or (role not in ROLES and not named) or action not in set(FLAG_ACTIONS) | set(SPECIAL) | {'opened'} or action == role:
        return 400, {'error': 'invalid'}       # (to the Trash from the Trash, to the Archive from the Archive: no)
    if action == 'opened':               # Quokka marks it read when it opens it; the index shows it at once
        return _index(service, account, role, uids, 'seen', 1) if role else (200, {'ok': True})
    if named:
        source = named
    else:
        with service.conn() as c:
            init(c)
            state = c.execute('SELECT raw FROM inbox_state WHERE account = ? AND role = ?', (account, role)).fetchone()
        if not state and role != 'inbox':
            return 404, {'error': 'no_folder'}
        source = state[0] if state else 'INBOX'
    acc = next((a for a in service.accounts() if a['user'] == account), None)
    if not acc or connect is None:
        return 404, {'error': 'not_watched'}
    started = time.monotonic()
    status, out = _act(account, acc, connect, service, action, role, source, uids, data)
    took = time.monotonic() - started
    (log.info if status == 200 else log.warning)('%s: %s %s in %s: %s %s (%.1f s)', account, action, uids[:5], source,
                                                 status, out.get('error', 'ok'), took)
    return status, out


def _act(account, acc, connect, service, action, role, source, uids, data):
    imap = None
    for attempt in (1, 2):              # a mail server may refuse a sign-in now and then (too many at once): once more
        try:
            imap = connect(acc)
            break
        except Exception as e:
            log.warning('%s: sign-in for %s (try %d): %s: %s', account, action, attempt, type(e).__name__, e)
            if attempt == 2:
                return 502, {'error': 'imap'}
            time.sleep(2)
    try:
        typ, why = imap.select(source)
        if typ != 'OK':
            log.warning('%s: folder %s not opened: %s', account, source, why)
            return 502, {'error': 'imap'}
        uidset = ','.join(map(str, uids))
        if action in FLAG_ACTIONS:
            op, flag, column, value = FLAG_ACTIONS[action]
            typ, _ = imap.uid('STORE', uidset, op, f'({flag})')
            if typ != 'OK':
                return 502, {'error': 'imap'}
            return _index(service, account, role, uids, column, value) if role else (200, {'ok': True})
        target = _imap_name(str(data.get('folder') or '')) or special_folder(imap, action)
        if not target:
            return 409, {'error': 'no_folder'}
        if not move(imap, uidset, target):
            log.warning('%s: the server refused moving to %s (capabilities: %s)', account, target,
                        ' '.join(sorted(str(c) for c in (imap.capabilities or ()))))
            return 502, {'error': 'imap'}
        _write_index(service, 'DELETE FROM inbox WHERE account = ? AND role = ? AND uid = ?', [(account, role, u) for u in uids])
        return 200, {'ok': True}
    except Exception as e:
        log.warning('%s: %s %s: %s: %s', account, action, uids[:5], type(e).__name__, e)
        return 502, {'error': 'imap'}
    finally:
        try:
            imap.logout()
        except Exception:
            pass


def handle_still(service, data, connect):
    """{account, role | in, uids} → {still: [uids]}: which of these emails are still in that folder, asked to the mail
    server (after an action Quokka got no answer to: was it done?)"""
    account = service.watched(data.get('account'))
    role = str(data.get('role') or ('' if data.get('in') else 'inbox'))
    named = _imap_name(str(data.get('in') or '')) if not role else ''
    try:
        uids = sorted({int(u) for u in (data.get('uids') or [])[:MAX_UIDS] if int(u) > 0})
    except (TypeError, ValueError):
        uids = []
    if not account:
        return 404, {'error': 'not_watched'}
    if not uids or (role not in ROLES and not named):
        return 400, {'error': 'invalid'}
    source = named
    if not named:
        with service.conn() as c:
            state = c.execute('SELECT raw FROM inbox_state WHERE account = ? AND role = ?', (account, role)).fetchone()
        source = state[0] if state else 'INBOX'
    acc = next((a for a in service.accounts() if a['user'] == account), None)
    if not acc or connect is None:
        return 404, {'error': 'not_watched'}
    try:
        imap = connect(acc)
    except Exception as e:
        log.warning('%s: sign-in for a check: %s: %s', account, type(e).__name__, e)
        return 502, {'error': 'imap'}
    try:
        if imap.select(source, readonly=True)[0] != 'OK':
            return 502, {'error': 'imap'}
        typ, found = imap.uid('SEARCH', None, 'UID', ','.join(map(str, uids)))
        if typ != 'OK':
            return 502, {'error': 'imap'}
        still = sorted({int(u) for u in ((found or [b''])[0] or b'').split()} & set(uids))
        still and log.warning('%s: %s still in %s after an action with no answer', account, still[:5], source)
        return 200, {'still': still}
    except Exception as e:
        log.warning('%s: check: %s: %s', account, type(e).__name__, e)
        return 502, {'error': 'imap'}
    finally:
        try:
            imap.logout()
        except Exception:
            pass


def _index(service, account, role, uids, column, value):
    _write_index(service, f'UPDATE inbox SET {column} = ? WHERE account = ? AND role = ? AND uid = ?',
                 [(value, account, role, u) for u in uids])
    return 200, {'ok': True}


def _write_index(service, sql, rows):
    """The index follows what the mail server already did. When a round holds the database (a slow mail server can keep
    it for long), it is not waited for: the action did happen, and the round's own reading of the folders brings the
    index up to date. Waiting made Quokka give up, show an error and put back an email that was gone."""
    try:
        c = sqlite3.connect(service.db_path, timeout=2)
        try:
            with c:
                c.executemany(sql, rows)
        finally:
            c.close()
    except sqlite3.Error as e:
        log.info('index not updated now (%s): the next round does it', e)


def move(imap, uidset, target):
    """These emails of the selected folder to another one: MOVE, else COPY and then removed (expunge_only)"""
    caps = {str(c).upper() for c in (imap.capabilities or ())}
    if 'MOVE' in caps:
        return imap.uid('MOVE', uidset, target)[0] == 'OK'
    if imap.uid('COPY', uidset, target)[0] != 'OK':
        return False
    return expunge_only(imap, uidset)


def expunge_only(imap, uidset):
    """These emails of the selected folder removed for good, and no other one. With UIDPLUS: UID EXPUNGE. Without it
    (Aruba's servers) EXPUNGE removes every email marked deleted in the folder: the others marked deleted lose the
    mark for that moment and get it back right after."""
    if 'UIDPLUS' in {str(c).upper() for c in (imap.capabilities or ())}:
        imap.uid('STORE', uidset, '+FLAGS', '(\\Deleted)')
        return imap.uid('EXPUNGE', uidset)[0] == 'OK'
    mine = {int(u) for u in str(uidset).split(',') if u.strip().isdigit()}
    typ, data = imap.uid('SEARCH', None, 'DELETED')
    if typ != 'OK':
        return False
    others = sorted({int(u) for u in ((data or [b''])[0] or b'').split()} - mine)
    spare = ','.join(map(str, others))
    if others and imap.uid('STORE', spare, '-FLAGS', '(\\Deleted)')[0] != 'OK':
        return False
    try:
        imap.uid('STORE', uidset, '+FLAGS', '(\\Deleted)')
        return imap.expunge()[0] == 'OK'
    finally:
        if others:
            imap.uid('STORE', spare, '+FLAGS', '(\\Deleted)')


_LIST = re.compile(rb'^\((?P<flags>[^)]*)\) (?:"(?:[^"\\]|\\.)*"|NIL) (?P<name>.+)$')
_LIST_DELIM = re.compile(rb'^\((?P<flags>[^)]*)\) (?:"(?P<delim>(?:[^"\\]|\\.)*)"|NIL) (?P<name>.+)$')


def _listing(imap):
    """[(special-use flags, name as IMAP writes it)] of every folder"""
    typ, data = imap.list()
    found = []
    for line in data or []:
        line = line[0] if isinstance(line, tuple) else line
        m = _LIST.match(line or b'')
        if m:
            found.append(({f.lower() for f in m.group('flags').decode('ascii', 'replace').split()},
                          m.group('name').decode('utf-8', 'replace').strip()))
    return found


def _pick(found, role):
    flag, names = ROLE_FOLDERS[role]
    for flags, name in found:
        if flag in flags and '\\noselect' not in flags:
            return name if name.startswith('"') else _quote(name)
    by_name = {_utf7_decode(name.strip('"')).lower(): name for flags, name in found if '\\noselect' not in flags}
    for n in names:
        if n in by_name:
            name = by_name[n]
            return name if name.startswith('"') else _quote(name)
    return ''


def special_folder(imap, action):
    """The server's Trash or Archive: by its special-use flag (RFC 6154), else by the usual names."""
    return _pick(_listing(imap), action)


def system_folders(imap):
    """{role: (name as IMAP writes it, quoted; name as people read it)} of the folders this mailbox has"""
    found = _listing(imap)
    out = {'inbox': ('INBOX', 'INBOX')}
    for role in ROLE_FOLDERS:
        raw = _pick(found, role)
        if raw:
            out[role] = (raw, _utf7_decode(raw[1:-1].replace('\\"', '"').replace('\\\\', '\\')))
    return out


def _utf7_decode(name):
    """IMAP's modified UTF-7 → text ("Gi&AOA- letti" → "Già letti")"""
    import base64
    def part(m):
        b = m.group(1)
        if not b:
            return '&'
        b = b.replace(',', '/')
        try:
            return base64.b64decode(b + '=' * (-len(b) % 4)).decode('utf-16-be')
        except Exception:
            return m.group(0)
    return re.sub(r'&([^-]*)-', part, name)


def _quote(name):
    return '"' + name.replace('\\', '\\\\').replace('"', '\\"') + '"'


def _imap_name(name):
    """A folder name as Quokka writes it (UTF-8) → quoted, in IMAP's modified UTF-7 (RFC 3501 5.1.3)."""
    name = name.strip()
    if not name or len(name) > 300 or any(c in name for c in '\r\n\0'):
        return ''
    out, buf = [], []

    def flush():
        if buf:
            import base64
            b = base64.b64encode(''.join(buf).encode('utf-16-be')).decode().rstrip('=').replace('/', ',')
            out.append('&' + b + '-')
            buf.clear()
    for ch in name:
        if 0x20 <= ord(ch) <= 0x7e:
            flush()
            out.append('&-' if ch == '&' else ch)
        else:
            buf.append(ch)
    flush()
    return _quote(''.join(out))


# ---------- searching everywhere (as Outlook does): on the mail servers, every folder, any date ----------

SEARCH_PER_FOLDER = 50          # the newest matches of each folder
SEARCH_LIMIT = 200              # all together, newest first
SEARCH_TEXT_BYTES = 2000


def _search_criteria(words):
    """IMAP SEARCH arguments for "all these words, anywhere in the email"; a word with accents goes as a literal
    (imaplib sends one per command: the others with accents are left to the first)"""
    args, literal = ['CHARSET', 'UTF-8'], None
    for w in words:
        if all(ord(ch) < 128 for ch in w):
            args += ['TEXT', '"' + w.replace('\\', '\\\\').replace('"', '\\"') + '"']
        elif literal is None:
            literal = w.encode()
    if literal is not None:
        args.append('TEXT')
    return args, literal


def _fetch_found(imap, uids):
    """{uid: (raw headers + start of the text, flags)} of these emails, read without marking them read"""
    out, current = {}, None
    typ, data = imap.uid('FETCH', ','.join(map(str, uids)),
                         f'(UID FLAGS BODY.PEEK[HEADER] BODY.PEEK[TEXT]<0.{SEARCH_TEXT_BYTES}>)')
    for item in data or []:
        meta = item[0] if isinstance(item, tuple) else item
        m = re.search(rb'UID (\d+)', meta or b'')
        if m:
            current = int(m.group(1))
            out.setdefault(current, [b'', b'', set()])
        if current is None:
            continue
        f = re.search(rb'FLAGS \(([^)]*)\)', meta or b'')
        if f:
            out[current][2] = {x.decode('utf-8', 'replace').lower() for x in f.group(1).split()}
        if isinstance(item, tuple):
            (out[current].__setitem__(0, item[1]) if b'HEADER' in meta.upper() else out[current].__setitem__(1, item[1]))
    return {uid: (h + t, flags) for uid, (h, t, flags) in out.items() if h}


def search_mailbox(imap, words, parse, categories, criteria=None, skip=(), per_folder=SEARCH_PER_FOLDER):
    """[row] of every folder of this mailbox matching all the words (or these IMAP criteria), the newest per_folder of
    each; skip: folder roles left out (trash, junk…)"""
    found, roles = _listing(imap), {}
    for role in ROLE_FOLDERS:
        raw = _pick(found, role)
        if raw:
            roles[raw] = role
    criteria, literal = (criteria, None) if criteria else _search_criteria(words)
    rows = []
    for flags, name in found:
        if '\\noselect' in flags or '\\nonexistent' in flags:
            continue
        raw = name if name.startswith('"') else _quote(name)
        if roles.get(raw) in skip:
            continue
        folder = _utf7_decode(raw[1:-1].replace('\\"', '"').replace('\\\\', '\\'))
        typ, _ = imap.select(raw, readonly=True)
        if typ != 'OK':
            continue
        if literal is not None:
            imap.literal = literal
        typ, data = imap.uid('SEARCH', *criteria)
        uids = sorted(map(int, (data[0] or b'').split()))[-per_folder:] if typ == 'OK' and data else []
        if not uids:
            continue
        role = 'inbox' if folder.upper() == 'INBOX' else roles.get(raw, '')
        for uid, (raw_mail, mail_flags) in _fetch_found(imap, uids).items():
            f = fields(raw_mail, parse(raw_mail), mail_flags, categories)
            mid = re.search(rb'^message-id:\s*(<[^>\r\n]+>)', raw_mail, re.I | re.M)
            rows.append({'uid': uid, 'folder': folder, 'role': role, 'message_id': mid.group(1).decode('utf-8', 'replace') if mid else '', **f})
    return rows


def handle_search(service, data, connect, parse, categories):
    """The mailboxes asked for, searched at the same time; a mailbox that does not answer is left out (and said)"""
    from concurrent.futures import ThreadPoolExecutor
    asked = [str(a) for a in (data.get('accounts') or [])][:20]
    words = [w for w in str(data.get('text') or '').split() if w][:5]
    if not words or connect is None or parse is None:
        return 400, {'error': 'invalid'}
    accounts = {a['user']: a for a in service.accounts()}
    targets = [(name, accounts[service.watched(name)]) for name in asked if service.watched(name) in accounts]

    def one(target):
        name, acc = target
        try:
            imap = connect(acc)
        except Exception as e:
            log.warning('%s: search: %s: %s', name, type(e).__name__, e)
            return name, None
        try:
            return name, search_mailbox(imap, words, parse, categories)
        except Exception as e:
            log.warning('%s: search: %s: %s', name, type(e).__name__, e)
            return name, None
        finally:
            try:
                imap.logout()
            except Exception:
                pass
    messages, failed = [], []
    with ThreadPoolExecutor(max_workers=max(1, min(8, len(targets)))) as pool:
        for name, rows in pool.map(one, targets):
            if rows is None:
                failed.append(name)
            else:
                messages += [dict(r, account=name, at=int(r['at'])) for r in rows]
    messages.sort(key=lambda m: (m['at'], m['uid']), reverse=True)
    return 200, {'messages': messages[:SEARCH_LIMIT], 'more': len(messages) > SEARCH_LIMIT, 'failed': failed}
