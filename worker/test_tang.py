"""Tests: the main key through Tang (tang.py) and the passwords sealed with it (secret.py, worker.unlock_with_tang)."""
import os

from cryptography.hazmat.primitives.asymmetric import ec

import secret
import tang
import worker

SECRET = 'x' * 40


def test_the_curve_arithmetic_agrees_with_cryptography():
    for k in (1, 2, 3, 2 ** 200 + 12345, tang.N - 1):
        mine = tang.mul(k, tang.G)
        theirs = ec.derive_private_key(k, ec.SECP521R1()).public_key().public_numbers()
        assert mine == (theirs.x, theirs.y) and tang.on_curve(mine)
    p, q = tang.mul(7, tang.G), tang.mul(11, tang.G)
    assert tang.add(tang.add(p, q), tang.neg(q)) == p and tang.add(p, tang.neg(p)) is None


class FakeTang:
    """The exchange as a Tang server does it, with its key s, without HTTP"""

    def __init__(self):
        self.s = 987654321987654321
        self.server = tang.jwk_of(tang.mul(self.s, tang.G))

    def http(self, url, body=None, timeout=10):
        if body is None:
            raise AssertionError('no advertisement in this test')
        import json
        return tang.jwk_of(tang.mul(self.s, tang.point_of(json.loads(body))))


def test_bind_and_recover_without_keeping_anything_useful(monkeypatch):
    fake = FakeTang()
    monkeypatch.setattr(tang, 'advertisement', lambda url, pin=None: (dict(fake.server, alg='ECMR', key_ops=['deriveKey']), 'sig'))
    monkeypatch.setattr(tang, '_http', fake.http)
    key = os.urandom(32)
    binding = tang.bind('http://tang.example:7500', key)
    assert key.hex() not in repr(binding) and tang.recover(binding) == key
    fake.s += 1                                                  # another server (or another key): nothing opens
    try:
        tang.recover(binding)
        assert False
    except ValueError:
        pass


def test_passwords_sealed_with_the_main_key_and_moved_at_unlock(tmp_path, monkeypatch):
    secret.unlock(None)
    monkeypatch.setenv('QUOKKA_SECRET', SECRET)
    conn = worker.db(str(tmp_path / 'w.db'))
    old = secret.seal('pw-old', 'me@example.it')
    assert old.startswith('enc:v1:')
    conn.execute("INSERT INTO from_quokka (account, password) VALUES ('me@example.it', ?)", (old,))
    conn.commit()
    main_key, waits = os.urandom(32), []
    calls = iter([OSError('no route'), (main_key, {'signer': 's'}, True)])

    def load_or_bind(path, url, pin=None):
        r = next(calls)
        if isinstance(r, Exception):
            raise r
        return r
    monkeypatch.setattr(tang, 'load_or_bind', load_or_bind)
    monkeypatch.setattr(worker, 'DATA', str(tmp_path))
    worker.unlock_with_tang(conn, 'http://tang.example:7500', wait=waits.append)
    assert waits == [30] and secret.unlocked()                  # it waited for Tang, then went on
    worker.seal_again(conn)                                      # main(), right after
    value = conn.execute('SELECT password FROM from_quokka').fetchone()[0]
    assert value.startswith('enc:v2:') and secret.open_(value, 'me@example.it') == 'pw-old'
    secret.unlock(None)                                          # the environment variable alone: not enough
    try:
        secret.open_(value, 'me@example.it')
        assert False
    except secret.Locked:
        pass
    assert secret.seal('x', 'me@example.it').startswith('enc:v1:')   # without Tang, as before


def test_passwords_sealed_before_the_rename_still_open_and_are_mended(tmp_path, monkeypatch):
    """The key is derived with "quokka-sorter": the first quokka-worker images used "quokka-worker" by mistake"""
    import base64, hashlib, hmac
    from cryptography.hazmat.primitives.ciphers.aead import AESGCM
    secret.unlock(None)
    monkeypatch.setenv('QUOKKA_SECRET', SECRET)

    def sealed_with(info):                                       # as secret.seal did, with that constant
        prk = hmac.new(b'\0' * 32, SECRET.encode(), hashlib.sha256).digest()
        k = hmac.new(prk, info, hashlib.sha256).digest()
        nonce = os.urandom(12)
        return 'enc:v1:' + base64.b64encode(nonce + AESGCM(k).encrypt(nonce, b'pw', b'me@example.it')).decode()
    by_sorter, by_mistake = sealed_with(b'quokka-sorter\x01'), sealed_with(b'quokka-worker\x01')
    assert secret.open_(by_sorter, 'me@example.it') == 'pw'      # what the sorter sealed: opens again
    assert secret.open_(by_mistake, 'me@example.it') == 'pw'     # what the first worker images sealed: too
    assert not secret.needs_sealing(by_sorter, 'me@example.it') and secret.needs_sealing(by_mistake, 'me@example.it')
    conn = worker.db(str(tmp_path / 'w.db'))
    conn.execute("INSERT INTO from_quokka (account, password) VALUES ('me@example.it', ?)", (by_mistake,))
    conn.commit()
    worker.seal_again(conn)
    value = conn.execute('SELECT password FROM from_quokka').fetchone()[0]
    assert value != by_mistake and not secret.needs_sealing(value, 'me@example.it') and secret.open_(value, 'me@example.it') == 'pw'
