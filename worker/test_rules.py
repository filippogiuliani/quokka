"""Tests: the mailbox's rules, the automatic reply, snooze and scheduled sending (rules.py, later.py)."""
import datetime
import re
from email.message import EmailMessage

import later
import push
import rules
import worker
from test_worker import FakeBox

SECRET = 'x' * 40


class RuleBox(FakeBox):
    """FakeBox that also marks and moves (Mailbox.mark / Mailbox.move)"""

    def __init__(self):
        super().__init__()
        self.moved = {}

    def add_raw(self, raw, flags=()):
        self.mails[self.next] = [raw, set(flags)]
        self.next += 1
        return self.next - 1

    def mark(self, uid, flag):
        self.mails[uid][1].add(flag.lower())

    def move(self, uid, folder):
        self.moved[uid] = folder
        del self.mails[uid]
        return True


def raw_mail(sender, subject, to='me@example.it', text='ciao', **headers):
    m = EmailMessage()
    m['From'], m['To'], m['Subject'] = sender, to, subject
    m['Message-ID'] = f'<{abs(hash((sender, subject)))}@example.it>'
    for k, v in headers.items():
        m[k.replace('_', '-')] = v
    m.set_content(text)
    return m.as_bytes()


def test_rules_are_cleaned():
    cats = ('bills', 'school')
    out = rules.clean_rules([
        {'from': 'scuola.example', 'folder': 'Scuola', 'category': 'school'},
        {'from': '', 'to': '', 'subject': '', 'read': True},           # no condition: would take every email
        {'subject': 'offerta'},                                         # no action
        {'subject': 'x', 'folder': 'INBOX'},                            # INBOX is no move: and then nothing left
        {'subject': 'fattura', 'category': 'nope', 'read': 1},          # unknown category dropped, read kept
    ], cats)
    assert out == [
        {'from': 'scuola.example', 'to': '', 'subject': '', 'folder': 'Scuola', 'category': 'school', 'read': False, 'flag': False},
        {'from': '', 'to': '', 'subject': 'fattura', 'folder': '', 'category': '', 'read': True, 'flag': False}]
    for bad in ('x', [1], [{}] * 60):
        try:
            rules.clean_rules(bad, cats)
            assert False, bad
        except ValueError:
            pass


def test_rules_match_without_case_or_accents():
    my = [{'from': 'comune.example', 'to': '', 'subject': '', 'folder': 'Comune', 'category': '', 'read': False, 'flag': True},
          {'from': '', 'to': '', 'subject': 'Città', 'folder': 'Altro', 'category': 'bills', 'read': True, 'flag': False}]
    head = rules.headers_of(raw_mail('Ufficio <tributi@comune.example>', 'TARI della CITTA 2027'))
    # both apply: the first move wins, marks add up
    assert rules.actions(my, head) == {'folder': 'Comune', 'category': 'bills', 'read': True, 'flag': True}
    assert rules.actions(my, rules.headers_of(raw_mail('Anna <anna@example.it>', 'Ciao'))) == \
        {'folder': '', 'category': '', 'read': False, 'flag': False}


def test_rules_in_the_round(tmp_path):
    conn = worker.db(str(tmp_path / 's.db'))
    rules.save_rules(conn, 'me@example.it', [
        {'from': 'scuola.example', 'to': '', 'subject': '', 'folder': 'Scuola', 'category': 'school', 'read': False, 'flag': False},
        {'from': '', 'to': '', 'subject': 'newsletter', 'folder': '', 'category': '', 'read': True, 'flag': True}])
    conn.execute("INSERT INTO push_sub (endpoint, account, keys, url, lang) VALUES ('https://push.example/1', 'me@example.it', '{}', 'https://q.example/', 'it')")
    box = RuleBox()
    old = box.add_raw(raw_mail('Segreteria <info@scuola.example>', 'Vecchia circolare'))
    worker.sort_round(conn, 'me@example.it', box)          # first start: old emails stay as they are
    assert old in box.mails and not box.moved
    school = box.add_raw(raw_mail('Segreteria <info@scuola.example>', 'Gita a Firenze'))
    news = box.add_raw(raw_mail('Club <club@example.org>', 'La newsletter di dicembre'))
    plain = box.add_raw(raw_mail('Anna <anna@example.it>', 'Cena'))
    worker.sort_round(conn, 'me@example.it', box)
    assert box.moved == {school: 'Scuola'}
    assert {'\\seen', '\\flagged'} <= box.mails[news][1]
    # notifications: only the email left in INBOX unread; the moved one is out of "All mailboxes" too
    queued = {r[0] for r in conn.execute('SELECT uid FROM push_pending')}
    assert queued == {plain}
    indexed = {r[0] for r in conn.execute("SELECT uid FROM inbox WHERE account = 'me@example.it'")}
    assert school not in indexed and news in indexed and plain in indexed
    cat = conn.execute('SELECT category, why FROM handled WHERE uid = ?', (school,)).fetchone()
    assert tuple(cat) == ('school', 'rule')


def test_vacation_settings():
    assert rules.clean_vacation({'on': True, 'text': 'Torno lunedì', 'start': '2026-12-20', 'end': '2027-01-06'})['on']
    for bad in ({'on': True, 'text': ''}, {'on': True, 'text': 'x', 'start': '2027-01-06', 'end': '2026-12-20'},
                {'on': True, 'text': 'x', 'start': 'domani'}):
        try:
            rules.clean_vacation(bad)
            assert False, bad
        except ValueError:
            pass
    vac = {'on': True, 'start': '2026-12-20', 'end': '2027-01-06'}
    assert rules.active(vac, datetime.date(2026, 12, 25))
    assert not rules.active(vac, datetime.date(2026, 12, 19)) and not rules.active(vac, datetime.date(2027, 1, 7))
    assert rules.active({'on': True}, datetime.date(2030, 1, 1)) and not rules.active({'on': False})


def test_who_gets_the_automatic_reply():
    me = 'me@example.it'
    h = lambda raw: rules.headers_of(raw)
    assert rules.why_not(me, h(raw_mail('Anna <anna@example.it>', 'Ciao'))) == ''
    assert rules.why_not(me, h(raw_mail('Anna <anna@example.it>', 'Ciao', to='altri@example.it'))) == 'not to me'
    assert rules.why_not(me, h(raw_mail('Shop <noreply@shop.example>', 'Ordine'))) == 'robot'
    assert rules.why_not(me, h(raw_mail('News <info@club.example>', 'Novità', List_Id='<club>'))) == 'list'
    assert rules.why_not(me, h(raw_mail('Anna <anna@example.it>', 'Fuori', Auto_Submitted='auto-replied'))) == 'automatic'
    assert rules.why_not(me, h(raw_mail('Bulk <a@b.example>', 'x', Precedence='bulk'))) == 'bulk'
    assert rules.why_not(me, h(raw_mail('Me <me@example.it>', 'nota'))) == 'own'
    assert rules.why_not(me, h(raw_mail('Anna <anna@example.it>', 'Promo')), 'promotions') == 'category'


def test_the_automatic_reply_once_a_week_and_sent(tmp_path):
    conn = worker.db(str(tmp_path / 's.db'))
    me = 'me@example.it'
    rules.save_vacation(conn, me, rules.clean_vacation({'on': True, 'text': 'Sono in ferie fino al 6 gennaio.',
                                                        'subject': 'In ferie', 'name': 'Mario Rossi'}))
    head = rules.headers_of(raw_mail('Anna <anna@example.it>', 'Ciao'))
    now = datetime.datetime(2026, 12, 24, 10, tzinfo=datetime.timezone.utc)
    assert rules.reply_for(conn, me, head, now=now)
    assert not rules.reply_for(conn, me, head, now=now + datetime.timedelta(days=3))     # once a week
    assert rules.reply_for(conn, me, head, now=now + datetime.timedelta(days=8))
    sent = []

    class Smtp:
        def sendmail(self, frm, to, data):
            sent.append((frm, to, data))

        def quit(self):
            pass
    assert rules.send_replies(conn, {'user': me}, 'pw', connect=lambda acc, pw: Smtp()) == 2
    frm, to, data = sent[0]
    assert frm == me and to == ['anna@example.it']
    text = data.decode()
    assert 'Auto-Submitted: auto-replied' in text and 'Subject: In ferie' in text and 'From: Mario Rossi <me@example.it>' in text
    assert 'In-Reply-To: <' in text and 'Sono in ferie' in text
    assert conn.execute('SELECT COUNT(*) FROM reply_out').fetchone()[0] == 0
    # a new message (settings saved again): everyone hears it once more
    rules.save_vacation(conn, me, rules.clean_vacation({'on': True, 'text': 'Rientrato.'}))
    assert rules.reply_for(conn, me, head, now=now + datetime.timedelta(days=9))


def test_the_round_queues_the_reply_only_for_new_unread(tmp_path):
    conn = worker.db(str(tmp_path / 's.db'))
    rules.save_vacation(conn, 'me@example.it', {'on': True, 'text': 'In ferie'})
    box = RuleBox()
    box.add_raw(raw_mail('Anna <anna@example.it>', 'Vecchia'))
    worker.sort_round(conn, 'me@example.it', box)                  # first start: no reply to old emails
    box.add_raw(raw_mail('Luca <luca@example.it>', 'Nuova'))
    box.add_raw(raw_mail('Marta <marta@example.it>', 'Già letta'), flags={'\\seen'})
    worker.sort_round(conn, 'me@example.it', box)
    assert [r[0] for r in conn.execute('SELECT rcpt FROM reply_out')] == ['luca@example.it']


def test_the_rules_through_the_service(tmp_path):
    db_path = str(tmp_path / 's.db')
    conn = worker.db(db_path)
    conn.execute("INSERT INTO folders (account, pos, name, delim, role, unseen, selectable) VALUES "
                 "('me@example.it', 0, 'INBOX', '/', 'inbox', 0, 1), ('me@example.it', 1, 'Scuola', '/', '', 0, 1)")
    conn.commit()
    svc = push.Service(db_path, str(tmp_path), lambda: [{'user': 'me@example.it', 'password': 'x'}], SECRET,
                       categories=('bills', 'school'))
    assert svc.handle('/rules', {'account': 'me@example.it'}) == (200, {'rules': [], 'folders': ['Scuola']})
    st, out = svc.handle('/rules', {'account': 'me@example.it', 'rules': [{'from': 'scuola', 'folder': 'Scuola'}]})
    assert st == 200 and out['rules'][0]['folder'] == 'Scuola'
    assert svc.handle('/rules', {'account': 'other@example.it'})[0] == 404
    assert svc.handle('/vacation', {'account': 'me@example.it', 'vacation': {'on': True, 'text': ''}})[0] == 400
    st, out = svc.handle('/vacation', {'account': 'me@example.it', 'vacation': {'on': True, 'text': 'Via'}})
    assert st == 200 and out['active'] and out['vacation']['text'] == 'Via'


def test_on_a_server_with_sieve_the_worker_keeps_the_rules_but_applies_nothing(tmp_path):
    db_path = str(tmp_path / 's.db')
    conn = worker.db(db_path)
    svc = push.Service(db_path, str(tmp_path), lambda: [{'user': 'me@example.it', 'password': 'x'}], SECRET,
                       categories=('bills', 'school'))
    svc.handle('/rules', {'account': 'me@example.it', 'sieve': 1, 'rules': [{'subject': 'gita', 'folder': 'Scuola'}]})
    svc.handle('/vacation', {'account': 'me@example.it', 'sieve': 1, 'vacation': {'on': True, 'text': 'In ferie'}})
    box = RuleBox()
    worker.sort_round(conn, 'me@example.it', box)
    trip = box.add_raw(raw_mail('Luca <luca@example.it>', 'La gita'))
    worker.sort_round(conn, 'me@example.it', box)
    assert trip in box.mails and not box.moved                         # Sieve moved it already (or chose not to)
    assert not conn.execute('SELECT 1 FROM reply_out').fetchone()      # Sieve answers
    assert svc.handle('/rules', {'account': 'me@example.it'})[1]['rules'][0]['folder'] == 'Scuola'   # still kept
    # the mailbox back on a server without Sieve: the worker applies them again
    svc.handle('/rules', {'account': 'me@example.it', 'sieve': 0})
    box.add_raw(raw_mail('Luca <luca@example.it>', 'Ancora la gita'))
    worker.sort_round(conn, 'me@example.it', box)
    assert list(box.moved.values()) == ['Scuola'] and conn.execute('SELECT 1 FROM reply_out').fetchone()


# ---------- snooze and scheduled sending ----------

class MemImap:
    """An IMAP server in memory: {folder (as IMAP writes it, quoted): {uid: [raw, flags]}}"""

    def __init__(self, folders):
        self.box = {k: dict(v) for k, v in folders.items()}
        self.next = 100
        self.capabilities = ('IMAP4REV1', 'MOVE', 'UIDPLUS')
        self.selected = None
        self.appended = []

    def _q(self, name):
        return name if name.startswith('"') else f'"{name}"'

    def list(self):
        return 'OK', [f'(\\HasNoChildren{" \\Sent" if "inviata" in n.lower() else ""}) "/" {n}'.encode() for n in self.box]

    def create(self, name):
        self.box.setdefault(self._q(name), {})
        return 'OK', [b'done']

    def subscribe(self, name):
        return 'OK', [b'done']

    def select(self, name, readonly=False):
        name = self._q(name)
        if name not in self.box:
            return 'NO', [b'no folder']
        self.selected = name
        return 'OK', [str(len(self.box[name])).encode()]

    def append(self, folder, flags, date, data):
        self.appended.append((folder, data))
        return 'OK', [b'done']

    def expunge(self):
        return 'OK', [None]

    def uid(self, cmd, *args):
        mails = self.box[self.selected]
        if cmd == 'SEARCH':
            mid = args[-1].strip('"')
            return 'OK', [' '.join(str(u) for u, (raw, _) in mails.items() if mid.encode() in raw).encode()]
        uids = [int(u) for u in str(args[0]).split(',')]
        if cmd == 'FETCH':
            out = []
            for u in uids:
                if u in mails:
                    raw = mails[u][0]
                    mid = re.search(rb'^Message-ID:[^\r\n]*\r?\n', raw, re.M | re.I)
                    part = raw if 'BODY.PEEK[]' in args[1] else (mid.group(0) if mid else b'\r\n')
                    out.append((f'{u} (UID {u} BODY[] {{{len(part)}}}'.encode(), part))
                    out.append(b')')
            return 'OK', out
        if cmd == 'STORE':
            for u in uids:
                for f in args[2].strip('()').split():
                    (mails[u][1].add if args[1].startswith('+') else mails[u][1].discard)(f)
            return 'OK', [None]
        if cmd == 'EXPUNGE':
            for u in uids:
                if '\\Deleted' in mails.get(u, [b'', set()])[1]:
                    del mails[u]
            return 'OK', [None]
        if cmd == 'MOVE':
            target = self._q(args[1])
            for u in uids:
                self.next += 1
                self.box[target][self.next] = mails.pop(u)
            return 'OK', [None]
        raise AssertionError(cmd)

    def logout(self):
        pass


def test_snooze_and_back(tmp_path):
    db_path = str(tmp_path / 's.db')
    conn = worker.db(db_path)
    imap = MemImap({'"INBOX"': {1: [raw_mail('Anna <anna@example.it>', 'Bolletta'), {'\\Seen'}]}})
    svc = push.Service(db_path, str(tmp_path), lambda: [{'user': 'me@example.it', 'password': 'x'}], SECRET, connect=lambda acc: imap)
    soon = (datetime.datetime.now(datetime.timezone.utc) + datetime.timedelta(hours=2)).isoformat()
    st, out = svc.handle('/snooze', {'account': 'me@example.it', 'folder': 'INBOX', 'uids': [1], 'until': soon, 'lang': 'it'})
    assert st == 200 and out['folder'] == 'Posticipate'
    assert imap.box['"INBOX"'] == {} and len(imap.box['"Posticipate"']) == 1
    assert svc.handle('/snooze', {'account': 'me@example.it', 'uids': [1], 'until': '2001-01-01T00:00:00Z'})[0] == 400  # past
    assert svc.handle('/snoozed', {'account': 'me@example.it'})[1]['emails'][0]['until'].endswith('Z')
    assert later.wake(conn, 'me@example.it', imap) == 0                          # not yet
    later_time = (datetime.datetime.now(datetime.timezone.utc) + datetime.timedelta(hours=3)).strftime('%Y-%m-%d %H:%M:%S')
    assert later.wake(conn, 'me@example.it', imap, now=later_time) == 1
    (raw, flags), = imap.box['"INBOX"'].values()
    assert b'Bolletta' in raw and '\\Seen' not in flags                             # back, unread
    assert conn.execute('SELECT COUNT(*) FROM snoozed').fetchone()[0] == 0


def test_scheduled_sending(tmp_path):
    db_path = str(tmp_path / 's.db')
    conn = worker.db(db_path)
    draft = EmailMessage()
    draft['From'], draft['To'], draft['Cc'], draft['Bcc'] = 'Me <me@example.it>', 'anna@example.it', 'luca@example.it', 'zia@example.it'
    draft['Subject'], draft['Message-ID'], draft['X-Draft-Info'] = 'Auguri', '<auguri@example.it>', 'type=reply; uid=3'
    draft['Date'] = 'Mon, 23 Nov 2026 10:00:00 +0100'
    draft.set_content('Buon Natale!')
    imap = MemImap({'"INBOX"': {}, '"Posta inviata"': {}})
    accounts = [{'user': 'me@example.it', 'password': 'x'}]
    svc = push.Service(db_path, str(tmp_path), lambda: accounts, SECRET, connect=lambda acc: imap)
    assert svc.handle('/schedule-folder', {'account': 'me@example.it', 'lang': 'it'}) == (200, {'folder': 'Programmate'})
    imap.box['"Programmate"'][7] = [draft.as_bytes(), {'\\Seen'}]
    at = '2026-12-24T23:59:00+01:00'
    assert svc.handle('/schedule', {'account': 'me@example.it', 'folder': 'Programmate', 'uid': 7, 'at': at}) == (200, {'ok': True})
    assert svc.handle('/scheduled', {'account': 'me@example.it'})[1]['emails'][0]['at'] == '2026-12-24T22:59:00Z'
    sent = []

    class Smtp:
        def sendmail(self, frm, to, data):
            sent.append((frm, to, data))

        def quit(self):
            pass
    args = (accounts, lambda acc: 'pw', lambda acc: imap, lambda acc, pw: Smtp())
    assert later.send_due(conn, 'me@example.it', imap, *args, now='2026-12-24 22:00:00') == 0      # not yet
    assert later.send_due(conn, 'me@example.it', imap, *args, now='2026-12-24 23:00:00') == 1
    frm, to, data = sent[0]
    assert frm == 'me@example.it' and to == ['anna@example.it', 'luca@example.it', 'zia@example.it']
    assert b'zia@example.it' not in data and b'X-Draft-Info' not in data and b'10:00:00 +0100' not in data   # Bcc stays secret
    assert imap.box['"Programmate"'] == {}                                     # out of the folder
    assert imap.appended and imap.appended[0][0] == '"Posta inviata"'          # a copy in Sent
    assert conn.execute('SELECT COUNT(*) FROM scheduled').fetchone()[0] == 0


def test_a_cancelled_scheduled_email_is_not_sent_and_a_failing_one_stops(tmp_path):
    conn = worker.db(str(tmp_path / 's.db'))
    imap = MemImap({'"Programmate"': {}})
    conn.execute("INSERT INTO scheduled (account, message_id, folder, send_from, at) VALUES "
                 "('me@example.it', '<gone@x>', '\"Programmate\"', 'me@example.it', '2026-01-01 00:00:00')")
    accounts = [{'user': 'me@example.it', 'password': 'x'}]

    def boom(acc, pw):
        raise OSError('smtp down')
    assert later.send_due(conn, 'me@example.it', imap, accounts, lambda a: 'pw', None, boom) == 0
    assert conn.execute('SELECT COUNT(*) FROM scheduled').fetchone()[0] == 0     # deleted in the folder: cancelled
    draft = EmailMessage()
    draft['From'], draft['To'], draft['Message-ID'], draft['Subject'] = 'me@example.it', 'a@example.it', '<s@x>', 'x'
    draft.set_content('x')
    imap.box['"Programmate"'][1] = [draft.as_bytes(), set()]
    conn.execute("INSERT INTO scheduled (account, message_id, folder, send_from, at) VALUES "
                 "('me@example.it', '<s@x>', '\"Programmate\"', 'me@example.it', '2026-01-01 00:00:00')")
    for _ in range(later.MAX_TRIES):
        later.send_due(conn, 'me@example.it', imap, accounts, lambda a: 'pw', None, boom)
    assert conn.execute('SELECT failed FROM scheduled').fetchone()[0] == 1
    assert '\\Flagged' in imap.box['"Programmate"'][1][1]                     # left there, starred


def test_an_email_that_went_out_is_never_sent_again(tmp_path):
    """SMTP took it, then taking it out of "Programmate" failed: the next rounds only retry that"""
    conn = worker.db(str(tmp_path / 's.db'))
    draft = EmailMessage()
    draft['From'], draft['To'], draft['Message-ID'], draft['Subject'] = 'me@example.it', 'a@example.it', '<once@x>', 'x'
    draft.set_content('x')
    imap = MemImap({'"Programmate"': {1: [draft.as_bytes(), set()]}, '"Posta inviata"': {}})
    conn.execute("INSERT INTO scheduled (account, message_id, folder, send_from, at) VALUES "
                 "('me@example.it', '<once@x>', '\"Programmate\"', 'me@example.it', '2026-01-01 00:00:00')")
    accounts, sent = [{'user': 'me@example.it', 'password': 'x'}], []

    class Smtp:
        def sendmail(self, frm, to, data):
            sent.append(to)

        def quit(self):
            pass
    store = imap.uid

    def broken(cmd, *args):                       # the server drops the connection on the STORE \Deleted
        if cmd == 'STORE' and '\\Deleted' in args[-1]:
            raise OSError('connection lost')
        return store(cmd, *args)
    imap.uid = broken
    args = (accounts, lambda a: 'pw', lambda a: imap, lambda a, pw: Smtp())
    assert later.send_due(conn, 'me@example.it', imap, *args) == 1
    assert later.send_due(conn, 'me@example.it', imap, *args) == 0
    assert len(sent) == 1 and len(imap.appended) == 1                          # once, and one copy in Sent
    assert 1 in imap.box['"Programmate"']                                       # still there…
    assert conn.execute('SELECT sent FROM scheduled').fetchone()[0] == 1
    assert later.handle_scheduled(type('S', (), {'watched': lambda s, a: a, 'conn': lambda s: conn})(),
                                  {'account': 'me@example.it'})[1]['emails'] == []   # not listed as waiting
    imap.uid = store                                                            # …until the server is back
    assert later.send_due(conn, 'me@example.it', imap, *args) == 0
    assert imap.box['"Programmate"'] == {} and len(sent) == 1
    assert conn.execute('SELECT COUNT(*) FROM scheduled').fetchone()[0] == 0


def test_a_snoozed_email_that_cannot_move_stays_snoozed(tmp_path):
    conn = worker.db(str(tmp_path / 's.db'))
    imap = MemImap({'"INBOX"': {}, '"Posticipate"': {4: [raw_mail('Anna <anna@example.it>', 'Bolletta'), {'\\Seen'}]}})
    mid = re.search(rb'Message-ID: (<[^>]+>)', imap.box['"Posticipate"'][4][0]).group(1).decode()
    conn.execute("INSERT INTO snoozed (account, message_id, folder, until) VALUES ('me@example.it', ?, '\"Posticipate\"', '2026-01-01 00:00:00')", (mid,))
    imap.capabilities = ('IMAP4REV1',)                                          # no MOVE: COPY, which this server refuses
    real_uid = imap.uid
    imap.uid = lambda cmd, *a: ('NO', [b'over quota']) if cmd == 'COPY' else real_uid(cmd, *a)
    assert later.wake(conn, 'me@example.it', imap, now='2026-01-01 01:00:00') == 0
    assert conn.execute('SELECT COUNT(*) FROM snoozed').fetchone()[0] == 1         # kept, tried again
    assert later.wake(conn, 'me@example.it', imap, now='2026-01-09 01:00:00') == 0
    assert conn.execute('SELECT COUNT(*) FROM snoozed').fetchone()[0] == 0         # after a week: forgotten
    conn.execute("INSERT INTO snoozed (account, message_id, folder, until) VALUES ('me@example.it', ?, '\"Posticipate\"', '2026-01-01 00:00:00')", (mid,))
    imap.uid = lambda cmd, *a: ('NO', [b'busy'])                               # a search the server refuses: not "gone"
    later.wake(conn, 'me@example.it', imap, now='2026-01-01 01:00:00')
    assert conn.execute('SELECT COUNT(*) FROM snoozed').fetchone()[0] == 1


def test_an_email_back_from_snooze_does_not_run_rules_and_reply_again(tmp_path):
    conn = worker.db(str(tmp_path / 's.db'))
    rules.save_rules(conn, 'me@example.it', [{'from': 'scuola.example', 'to': '', 'subject': '', 'folder': 'Scuola',
                                              'category': '', 'read': False, 'flag': False}])
    rules.save_vacation(conn, 'me@example.it', {'on': True, 'text': 'Via'})
    box = RuleBox()
    box.add_raw(raw_mail('X <x@example.it>', 'Prima'))
    worker.sort_round(conn, 'me@example.it', box)
    raw = raw_mail('Segreteria <info@scuola.example>', 'Circolare')
    mid = re.search(rb'Message-ID: (<[^>]+>)', raw).group(1).decode()
    conn.execute("INSERT INTO woken (account, message_id) VALUES ('me@example.it', ?)", (mid,))
    uid = box.add_raw(raw)
    worker.sort_round(conn, 'me@example.it', box)
    assert uid in box.mails and not box.moved                                    # the rule moved it once already
    assert conn.execute('SELECT COUNT(*) FROM reply_out').fetchone()[0] == 0     # no second automatic reply
    assert conn.execute('SELECT COUNT(*) FROM woken').fetchone()[0] == 0
    other = box.add_raw(raw_mail('Segreteria <info@scuola.example>', 'Nuova'))
    worker.sort_round(conn, 'me@example.it', box)
    assert box.moved == {other: 'Scuola'}                                       # a new one still follows the rule
