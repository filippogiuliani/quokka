"""Tests: to do (tasks.py): the starred emails of every folder, due dates, done, the reminder."""
import datetime
import re

import push
import worker
import tasks
from test_rules import MemImap, raw_mail, SECRET


class StarImap(MemImap):
    """MemImap that also answers SEARCH FLAGGED and the FETCH of the search everywhere"""

    def list(self):
        out = []
        for n in self.box:
            special = ' \\Trash' if 'cestino' in n.lower() else ''
            out.append(f'(\\HasNoChildren{special}) "/" {n}'.encode())
        return 'OK', out

    def uid(self, cmd, *args):
        mails = self.box[self.selected]
        if cmd == 'SEARCH' and args and args[0] == 'FLAGGED':
            return 'OK', [' '.join(str(u) for u, (_, f) in mails.items() if '\\Flagged' in f).encode()]
        if cmd == 'FETCH' and 'BODY.PEEK[HEADER]' in args[1]:
            out = []
            for u in [int(x) for x in str(args[0]).split(',')]:
                raw, flags = mails[u]
                head, _, text = raw.partition(b'\n\n')
                out.append((f'{u} (UID {u} FLAGS ({" ".join(sorted(flags))}) BODY[HEADER] {{{len(head)}}}'.encode(), head + b'\n\n'))
                out.append((f' BODY[TEXT]<0> {{{len(text)}}}'.encode(), text))
                out.append(b')')
            return 'OK', out
        return super().uid(cmd, *args)


def service(tmp_path, imap):
    db_path = str(tmp_path / 's.db')
    conn = worker.db(db_path)
    svc = push.Service(db_path, str(tmp_path), lambda: [{'user': 'me@example.it', 'password': 'x'}], SECRET,
                       connect=lambda acc: imap, parse=worker.parse, categories=('bills',))
    return conn, svc


def test_starred_emails_of_every_folder_with_due_dates(tmp_path):
    imap = StarImap({
        '"INBOX"': {1: [raw_mail('Anna <anna@example.it>', 'Firmare il modulo'), {'\\Flagged'}],
                    2: [raw_mail('Luca <luca@example.it>', 'Niente da fare'), set()]},
        '"Scuola"': {5: [raw_mail('Scuola <info@scuola.example>', 'Pagare la gita'), {'\\Flagged', '\\Seen'}]},
        '"Cestino"': {9: [raw_mail('X <x@example.it>', 'Buttata'), {'\\Flagged'}]},
    })
    conn, svc = service(tmp_path, imap)
    st, out = svc.handle('/tasks', {'accounts': ['me@example.it']})
    assert st == 200 and sorted(m['subject'] for m in out['messages']) == ['Firmare il modulo', 'Pagare la gita']  # not the Trash
    # a due date on the school one: it goes first
    st, r = svc.handle('/task', {'account': 'me@example.it', 'folder': 'Scuola', 'uid': 5, 'due': '2026-12-01', 'subject': 'Pagare la gita'})
    assert st == 200 and r['due'] == '2026-12-01'
    st, out = svc.handle('/tasks', {'accounts': ['me@example.it']})
    assert [(m['subject'], m['due'], m['folder']) for m in out['messages']] == [
        ('Pagare la gita', '2026-12-01', 'Scuola'), ('Firmare il modulo', '', 'INBOX')]
    assert svc.handle('/task', {'account': 'me@example.it', 'uid': 2, 'due': 'domani'})[0] == 400
    # a due date on an email without the star: it gets the star
    assert svc.handle('/task', {'account': 'me@example.it', 'folder': 'INBOX', 'uid': 2, 'due': ''})[0] == 200
    assert '\\Flagged' in imap.box['"INBOX"'][2][1]
    # done: the star goes, $Completed comes, the due date goes
    assert svc.handle('/task-done', {'account': 'me@example.it', 'folder': 'Scuola', 'uid': 5}) == (200, {'ok': True})
    assert imap.box['"Scuola"'][5][1] == {'\\Seen', '$Completed'}
    assert conn.execute("SELECT COUNT(*) FROM task WHERE due != ''").fetchone()[0] == 0
    # the star taken off elsewhere: the due date is dropped when the list is read
    svc.handle('/task', {'account': 'me@example.it', 'folder': 'INBOX', 'uid': 1, 'due': '2026-12-03'})
    imap.box['"INBOX"'][1][1].discard('\\Flagged')
    svc.handle('/tasks', {'accounts': ['me@example.it']})
    assert conn.execute("SELECT COUNT(*) FROM task WHERE due != ''").fetchone()[0] == 0
    assert svc.handle('/tasks', {'accounts': ['other@example.it']}) == (200, {'messages': [], 'failed': []})


def test_what_is_due_and_the_reminder(tmp_path):
    conn, svc = service(tmp_path, None)
    today = datetime.date.today()
    conn.executemany('INSERT INTO task (account, message_id, due, subject) VALUES (?,?,?,?)', [
        ('me@example.it', '<a@x>', (today - datetime.timedelta(days=1)).isoformat(), 'Pagare la mensa'),
        ('me@example.it', '<b@x>', today.isoformat(), 'Firmare il modulo'),
        ('me@example.it', '<c@x>', (today + datetime.timedelta(days=3)).isoformat(), 'Più avanti'),
        ('me@example.it', '<d@x>', '', 'Senza data')])
    conn.execute("INSERT INTO push_sub (endpoint, account, keys, url, lang) VALUES ('https://push.example/1', 'me@example.it', '{}', 'https://q.example/', 'it')")
    conn.commit()
    st, out = svc.handle('/task-due', {'accounts': ['me@example.it']})
    assert out['due'] == 2 and out['dues']['<c@x>'] > today.isoformat()
    sent = []
    morning = datetime.datetime.combine(today, datetime.time(7))
    assert tasks.remind(conn, str(tmp_path), now=morning, send=lambda *a: sent.append(a) or 201) == 0   # too early
    nine = datetime.datetime.combine(today, datetime.time(9, 1))
    assert tasks.remind(conn, str(tmp_path), now=nine, send=lambda *a: sent.append(a) or 201) == 1
    data = sent[0][1]
    assert data['title'] == 'Da fare oggi' and 'Pagare la mensa' in data['body'] and 'altre 1' in data['body']
    assert 'quokka-tasks=1' in data['url']
    assert tasks.remind(conn, str(tmp_path), now=nine, send=lambda *a: sent.append(a) or 201) == 0   # once


def test_an_email_without_message_id_still_gets_a_due_date(tmp_path):
    imap = StarImap({'"INBOX"': {3: [b'From: Anna <anna@example.it>\nTo: me@example.it\nSubject: Senza id\n\nciao', set()]}})
    conn, svc = service(tmp_path, imap)
    assert svc.handle('/task', {'account': 'me@example.it', 'folder': 'INBOX', 'uid': 3, 'due': '2026-12-02'})[0] == 200
    st, out = svc.handle('/tasks', {'accounts': ['me@example.it']})
    assert [(m['subject'], m['due']) for m in out['messages']] == [('Senza id', '2026-12-02')]


def test_one_reminder_per_device_for_all_its_mailboxes(tmp_path):
    conn, svc = service(tmp_path, None)
    today = datetime.date.today().isoformat()
    conn.executemany('INSERT INTO task (account, message_id, due, subject) VALUES (?,?,?,?)', [
        ('me@example.it', '<a@x>', today, 'Pagare la mensa'), ('work@example.it', '<b@x>', today, 'Mandare il report')])
    conn.executemany("INSERT INTO push_sub (endpoint, account, keys, url, lang) VALUES (?, ?, '{}', 'https://q.example/', 'it')", [
        ('https://push.example/phone', 'me@example.it'), ('https://push.example/phone', 'work@example.it'),
        ('https://push.example/pc', 'work@example.it')])
    conn.commit()
    sent = []
    nine = datetime.datetime.combine(datetime.date.today(), datetime.time(9, 1))
    assert tasks.remind(conn, str(tmp_path), now=nine, send=lambda *a: sent.append(a) or 201) == 2
    by = {s[0]['endpoint']: s[1] for s in sent}
    assert 'altre 1' in by['https://push.example/phone']['body'] and 'quokka-account' not in by['https://push.example/phone']['url']
    assert by['https://push.example/pc']['body'] == 'Mandare il report' and 'quokka-account=work%40example.it' in by['https://push.example/pc']['url']


def test_with_quokka_notifying_the_reminder_goes_through_it_and_no_email_is_queued(tmp_path, monkeypatch):
    monkeypatch.setenv('QUOKKA_PUSH_URL', 'http://quokka:8888/index.php?PushNotificationsNotify')
    monkeypatch.setenv('PUSH_NOTIFICATIONS_SECRET', 'p' * 24)
    conn, svc = service(tmp_path, None)
    today = datetime.date.today().isoformat()
    conn.executemany('INSERT INTO task (account, message_id, due, subject) VALUES (?,?,?,?)', [
        ('me@example.it', '<a@x>', today, 'Pagare la mensa'), ('me@example.it', '<b@x>', today, 'Firmare'),
        ('work@example.it', '<c@x>', today, 'Mandare il report')])
    conn.execute("INSERT INTO push_sub (endpoint, account, keys, url, lang) VALUES ('https://push.example/1', 'me@example.it', '{}', 'https://q.example/', 'it')")
    conn.commit()
    push.queue(conn, 'me@example.it', 7, 'Anna', 'Cena')               # Dovecot and Quokka notify the emails
    assert not conn.execute('SELECT 1 FROM push_pending').fetchone()
    sent = []
    nine = datetime.datetime.combine(datetime.date.today(), datetime.time(9, 1))
    taken = {'me@example.it': True, 'work@example.it': False}            # Quokka not answering for one: tried again
    assert tasks.remind(conn, str(tmp_path), now=nine, send=lambda acc, data: sent.append((acc, data)) or taken[acc]) == 1
    acc, data = sent[0]
    assert acc == 'me@example.it' and data['title'] == 'Da fare oggi' and data['body'] == 'Pagare la mensa, e altre 1 cose da fare'
    assert data['url'] == '?quokka-account=me%40example.it&quokka-tasks=1#/mailbox/INBOX' and data['icon'] == 'quokka-icon.png'
    sent.clear()
    taken['work@example.it'] = True
    assert tasks.remind(conn, str(tmp_path), now=nine, send=lambda acc, data: sent.append((acc, data)) or taken[acc]) == 1
    assert [a for a, _ in sent] == ['work@example.it']


def test_via_quokka_posts_the_message_with_the_secret(monkeypatch):
    import http.server
    import threading
    got = {}

    class H(http.server.BaseHTTPRequestHandler):
        def do_POST(self):
            got['auth'] = self.headers['Authorization']
            got['body'] = self.rfile.read(int(self.headers['Content-Length']))
            self.send_response(200)
            self.end_headers()
            self.wfile.write(b'ok')

        def log_message(self, *a):
            pass
    srv = http.server.HTTPServer(('127.0.0.1', 0), H)
    threading.Thread(target=srv.handle_request, daemon=True).start()
    monkeypatch.setenv('QUOKKA_PUSH_URL', f'http://127.0.0.1:{srv.server_port}/index.php?PushNotificationsNotify')
    monkeypatch.setenv('PUSH_NOTIFICATIONS_SECRET', 's' * 24)
    assert push.via_quokka('me@example.it', {'title': 'Da fare oggi', 'body': 'x', 'url': '?a=1'})
    import base64
    import json
    assert got['auth'] == 'Basic ' + base64.b64encode(b'dovecot:' + b's' * 24).decode()
    assert json.loads(got['body']) == {'title': 'Da fare oggi', 'body': 'x', 'url': '?a=1', 'user': 'me@example.it', 'event': 'notify'}
