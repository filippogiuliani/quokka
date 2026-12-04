"""Tests: a mailbox merged into the main one, with two mailboxes in memory."""
import re

import merge
import push
import worker


class Server:
    """An IMAP INBOX in memory: uid → [raw, flags, date]; no UIDPLUS (as Aruba)"""

    def __init__(self, uidvalidity=7, keywords=True):
        self.mails, self.next, self.uidvalidity, self.keywords = {}, 1, uidvalidity, keywords
        self.capabilities = ('IMAP4REV1',)
        self.appends = []

    def put(self, raw, flags=(), date='"01-Dec-2026 10:00:00 +0100"'):
        self.mails[self.next] = [raw, set(flags), date]
        self.next += 1
        return self.next - 1

    def select(self, name, readonly=False):
        return 'OK', [str(len(self.mails)).encode()]

    def response(self, what):
        return what, [str(self.uidvalidity).encode()]

    def uid(self, cmd, *args):
        if cmd == 'SEARCH':
            crit = args[1]
            if crit == 'ALL':
                found = sorted(self.mails)
            elif crit == 'DELETED':
                found = [u for u, m in self.mails.items() if '\\Deleted' in m[1]]
            else:
                mid = re.search(r'"(<[^>]+>)"', crit).group(1).encode()
                found = [u for u, m in self.mails.items() if b'Message-ID: ' + mid in m[0]]
            return 'OK', [' '.join(map(str, found)).encode()]
        if cmd == 'FETCH':
            u = int(args[0])
            if u not in self.mails:
                return 'OK', [None]
            raw, flags, date = self.mails[u]
            return 'OK', [(f'1 (UID {u} FLAGS ({" ".join(sorted(flags))}) INTERNALDATE {date} BODY[] {{{len(raw)}}}'.encode(), raw), b')']
        if cmd == 'STORE':
            uids, op, flags = args
            for u in map(int, uids.split(',')):
                f = set(flags.strip('()').split())
                self.mails[u][1] = (self.mails[u][1] | f) if op.startswith('+') else (self.mails[u][1] - f)
            return 'OK', [None]
        raise AssertionError(cmd)

    def expunge(self):
        for u in [u for u, m in self.mails.items() if '\\Deleted' in m[1]]:
            del self.mails[u]
        return 'OK', [None]

    def append(self, folder, flags, date, raw):
        fl = set(flags.strip('()').split())
        if not self.keywords and any(not f.startswith('\\') for f in fl):
            return 'NO', [b'keywords not allowed']
        self.appends.append((flags, date))
        self.put(raw, fl, date)
        return 'OK', [None]

    def logout(self):
        pass


def raw(n, mid=True):
    return (f'From: a{n}@example.it\r\nSubject: Email {n}\r\n' + (f'Message-ID: <m{n}@example.it>\r\n' if mid else '')
            + '\r\nText\r\n').encode()



def setup(tmp_path):
    conn = worker.db(str(tmp_path / 'w.db'))
    svc = push.Service(str(tmp_path / 'w.db'), str(tmp_path), lambda: [{'user': 'postmaster@example.it'}, {'user': 'me@example.it'}], 'x' * 32)
    return conn, svc


def test_only_new_emails_go_over_then_the_old_ones_when_asked(tmp_path):
    conn, svc = setup(tmp_path)
    assert svc.handle('/merge-set', {'account': 'postmaster@example.it', 'into': 'me@example.it'})[1]['into'] == 'me@example.it'
    src, dst = Server(), Server()
    src.put(raw(1)), src.put(raw(2))                                 # there before: old
    assert merge.run(conn, 'postmaster@example.it', src, lambda: dst) == 0 and not dst.mails
    st = svc.handle('/merge', {'account': 'postmaster@example.it'})[1]
    assert st['started'] and st['old_left'] == 2 and not st['old']
    src.put(raw(3), {'\\Seen', '\\Flagged', 'bills', '\\Recent'}, '"03-Dec-2026 09:30:00 +0100"')
    src.put(raw(4, mid=False))
    assert merge.run(conn, 'postmaster@example.it', src, lambda: dst) == 2
    assert sorted(src.mails) == [1, 2]
    got = {m[0]: m for m in dst.mails.values()}
    assert got[raw(3)][1] == {'\\Seen', '\\Flagged', 'bills', 'mailbox:postmaster@example.it'}
    assert got[raw(3)][2] == '"03-Dec-2026 09:30:00 +0100"' and raw(4, mid=False) in got
    assert svc.handle('/merge-old', {'account': 'postmaster@example.it'})[1]['old'] is True
    assert merge.run(conn, 'postmaster@example.it', src, lambda: dst) == 2
    assert not src.mails and len(dst.mails) == 4
    st = svc.handle('/merge', {'account': 'postmaster@example.it'})[1]
    assert st['old_left'] == 0 and not st['old'] and st['moved'] == 4


def test_already_in_the_main_mailbox_only_removed_and_marked_deleted_ones_kept(tmp_path):
    conn, svc = setup(tmp_path)
    svc.handle('/merge-set', {'account': 'postmaster@example.it', 'into': 'me@example.it'})
    src, dst = Server(), Server()
    keep = src.put(raw(9), {'\\Deleted'})                           # someone's own deleted mark: not expunged by us
    merge.run(conn, 'postmaster@example.it', src, lambda: dst)
    src.put(raw(5)), dst.put(raw(5))                                 # sent to both addresses
    assert merge.run(conn, 'postmaster@example.it', src, lambda: dst) == 1
    assert list(src.mails) == [keep] and '\\Deleted' in src.mails[keep][1] and len(dst.mails) == 1


def test_a_server_without_keywords_still_gets_the_email(tmp_path):
    conn, svc = setup(tmp_path)
    svc.handle('/merge-set', {'account': 'postmaster@example.it', 'into': 'me@example.it'})
    src, dst = Server(), Server(keywords=False)
    merge.run(conn, 'postmaster@example.it', src, lambda: dst)
    src.put(raw(1), {'\\Seen', 'bills'})
    assert merge.run(conn, 'postmaster@example.it', src, lambda: dst) == 1
    assert list(dst.mails.values())[0][1] == {'\\Seen'}


def test_not_copied_means_not_removed(tmp_path):
    conn, svc = setup(tmp_path)
    svc.handle('/merge-set', {'account': 'postmaster@example.it', 'into': 'me@example.it'})
    src, dst = Server(), Server()
    merge.run(conn, 'postmaster@example.it', src, lambda: dst)
    src.put(raw(1))
    dst.append = lambda *a: ('NO', [b'over quota'])
    assert merge.run(conn, 'postmaster@example.it', src, lambda: dst) == 0 and len(src.mails) == 1


def test_settings_refuse_chains_and_strangers(tmp_path):
    conn, svc = setup(tmp_path)
    assert svc.handle('/merge-set', {'account': 'postmaster@example.it', 'into': 'other@example.it'})[0] == 404
    assert svc.handle('/merge-set', {'account': 'me@example.it', 'into': 'me@example.it'})[1]['error'] == 'same'
    svc.handle('/merge-set', {'account': 'postmaster@example.it', 'into': 'me@example.it'})
    assert svc.handle('/merge-set', {'account': 'me@example.it', 'into': 'postmaster@example.it'})[1]['error'] == 'chain'
    assert svc.handle('/merge-set', {'account': 'postmaster@example.it', 'into': ''})[1]['into'] == ''
    assert svc.handle('/merge', {'account': 'postmaster@example.it'})[1]['started'] is False
