"""Once, when updating from a Quokka with the worker (quokka-worker) to one without: what the worker kept, into
Quokka's data folder, so nothing is lost:

  - what the categories learned (senders and corrections) → storage/<domain>/<user>/auto-categories-brain
  - snoozed emails, due dates of "Da fare"                → quokka-later/<sha1 of the address>.json
  - scheduled emails                                      → send-later/<sha1 of the address>.json
  - merged mailboxes                                       → storage/<domain>/<main user>/quokka-merge
  - the rules and automatic replies the worker applied: printed, to type again in Settings → Regole (they become
    the mailbox's Sieve script)

With both stacks stopped (Quokka's data folder and the worker's), e.g.:

    docker run --rm -v /srv/quokka/worker:/w:ro -v /srv/quokka/data:/q -v $PWD/from-worker.py:/f.py:ro \
      python:3.12-alpine python /f.py /w/worker.db /q/_data_/_default_

Files already there are left as they are (--force writes over them). Quokka gives the folder to its own user when
it starts.
"""
import base64
import calendar
import datetime
import hashlib
import json
import os
import re
import sqlite3
import sys


def utf7(name):
    """IMAP's modified UTF-7 → text"""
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


def shown(raw):
    return utf7(raw.strip('"').replace('\\"', '"').replace('\\\\', '\\'))


def unix(value):
    return calendar.timegm(datetime.datetime.strptime(value, '%Y-%m-%d %H:%M:%S').timetuple())


def table(conn, name):
    return bool(conn.execute("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?", (name,)).fetchone())


def write(path, data, force):
    if os.path.exists(path) and not force:
        print(f'  kept (already there): {path}')
        return
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, 'w') as f:
        json.dump(data, f)
    print(f'  written: {path}')


def storage(out, email, key):
    local, _, domain = email.strip().lower().rpartition('@')
    return os.path.join(out, 'storage', domain, local, key)


def main(db, out, force=False):
    conn = sqlite3.connect(f'file:{db}?mode=ro', uri=True)
    conn.row_factory = sqlite3.Row
    accounts = set()
    for t in ('sender', 'example', 'snoozed', 'scheduled', 'task', 'merge'):
        if table(conn, t):
            accounts |= {r[0] for r in conn.execute(f'SELECT DISTINCT account FROM {t}')}

    for account in sorted(accounts):
        print(account)
        senders = {r['key']: r['category'] for r in conn.execute('SELECT key, category FROM sender WHERE account = ?', (account,))} \
            if table(conn, 'sender') else {}
        examples = [[r['category'], json.loads(r['features'])] for r in conn.execute(
            'SELECT category, features FROM example WHERE account = ? ORDER BY rowid DESC LIMIT 3000', (account,))][::-1] \
            if table(conn, 'example') else []
        if senders or examples:
            write(storage(out, account, 'auto-categories-brain'), {'senders': senders, 'examples': examples}, force)

        later = {'email': account, 'snoozed': {}, 'tasks': {}, 'at': 0}
        send = {'email': account, 'scheduled': {}, 'at': 0}
        if table(conn, 'snoozed'):
            for r in conn.execute('SELECT message_id, folder, until FROM snoozed WHERE account = ?', (account,)):
                later['snoozed'][r['message_id']] = {'folder': shown(r['folder']), 'until': unix(r['until'])}
        if table(conn, 'scheduled'):
            for r in conn.execute('SELECT * FROM scheduled WHERE account = ?', (account,)):
                send['scheduled'][r['message_id']] = {'folder': shown(r['folder']), 'from': r['send_from'],
                                                       'at': unix(r['at']), 'tries': r['tries'], 'failed': bool(r['failed']),
                                                       'sent': bool(r['sent']) if 'sent' in r.keys() else False}
        if table(conn, 'task'):
            for r in conn.execute('SELECT message_id, due, subject, reminded FROM task WHERE account = ?', (account,)):
                later['tasks'][r['message_id']] = {'due': r['due'], 'subject': r['subject'], 'reminded': bool(r['reminded'])}
        name = hashlib.sha1(account.strip().lower().encode()).hexdigest() + '.json'
        if later['snoozed'] or later['tasks']:
            write(os.path.join(out, 'quokka-later', name), later, force)
        if send['scheduled']:
            write(os.path.join(out, 'send-later', name), send, force)

    if table(conn, 'merge'):
        into = {}
        for r in conn.execute('SELECT * FROM merge'):
            into.setdefault(r['into_box'], {})[r['account']] = {
                'into': r['into_box'], 'uidvalidity': r['uidvalidity'], 'since': r['since_uid'], 'old': bool(r['old']),
                'old_left': r['old_left'], 'moved': r['moved'], 'error': ''}
            if r['since_uid'] is None:
                del into[r['into_box']][r['account']]['since']
        for main_box, rows in into.items():
            print(f'{main_box}: merged {", ".join(rows)}')
            write(storage(out, main_box, 'quokka-merge'), rows, force)

    for t, what in (('rule_set', 'rules'), ('vacation', 'automatic reply')):
        if table(conn, t):
            rows = conn.execute(f'SELECT * FROM {t}').fetchall()
            if rows:
                print(f'\nThe {what} the worker applied (type them again in Settings → Regole):')
                for r in rows:
                    print('  ' + json.dumps({k: r[k] for k in r.keys()}, ensure_ascii=False))


if __name__ == '__main__':
    args = [a for a in sys.argv[1:] if a != '--force']
    if len(args) != 2:
        sys.exit(__doc__)
    main(args[0], args[1], '--force' in sys.argv)
