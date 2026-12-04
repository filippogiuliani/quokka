"""The mailbox passwords in accounts.json, encrypted: "enc:v1:<base64>" (AES-256-GCM, 12-byte nonce first).

The key comes from QUOKKA_SECRET (the same environment variable Quokka uses) through HKDF-SHA256, so the file alone,
or a backup of it, gives nothing away. With a Tang server (WORKER_TANG_URL, tang.py) the passwords Quokka passes on
are sealed "enc:v2", with the main key too: then the environment variable and the data together still open nothing
without the Tang server, which is on another machine. The mailbox address is bound in as associated data: a value copied onto
another entry does not open.

    docker run --rm -it -e QUOKKA_SECRET=… <image> encrypt      asks for the address and password, prints the entry
"""
import base64
import hashlib
import hmac
import os

from cryptography.hazmat.primitives.ciphers.aead import AESGCM

PREFIX = 'enc:v1:'
PREFIX2 = 'enc:v2:'          # with the main key from Tang too (tang.py): the environment variable alone opens nothing

_main = None                 # the main key, in memory only, once Tang gave it (unlock)

# The constant the key is derived with. It still says "sorter", the service's name when the first passwords were
# sealed: it is part of the key, so changing it makes every password sealed so far impossible to open.
INFO = b'quokka-sorter\x01'
# Used by mistake by the first quokka-worker images (2026-12-03/04): still opened, and sealed again (needs_sealing)
INFO_WRONG = b'quokka-worker\x01'


class Locked(Exception):
    """A password sealed with the main key, and Tang has not given it yet"""


def unlock(main_key):
    global _main
    _main = main_key


def unlocked():
    return _main is not None


def key2(secret=None, info=INFO):
    from cryptography.hazmat.primitives import hashes
    from cryptography.hazmat.primitives.kdf.hkdf import HKDF
    if _main is None:
        raise Locked('the main key is not there: is the Tang server reachable?')
    return HKDF(algorithm=hashes.SHA256(), length=32, salt=_main,
                info=b'quokka-worker passwords v2').derive(key(secret, info))


def key(secret=None, info=INFO):
    secret = secret if secret is not None else os.environ.get('QUOKKA_SECRET', '')
    if len(secret) < 32:
        raise ValueError('QUOKKA_SECRET is missing or shorter than 32 characters')
    prk = hmac.new(b'\0' * 32, secret.encode(), hashlib.sha256).digest()          # HKDF extract, no salt
    return hmac.new(prk, info, hashlib.sha256).digest()                       # HKDF expand, one block


def seal(password, user, secret=None):
    """With the main key when Tang gave it (enc:v2), else with the environment variable alone (enc:v1)"""
    nonce = os.urandom(12)
    k, prefix = (key2(secret), PREFIX2) if _main is not None else (key(secret), PREFIX)
    data = AESGCM(k).encrypt(nonce, password.encode(), user.strip().lower().encode())
    return prefix + base64.b64encode(nonce + data).decode()


def _open(value, user, secret, info):
    k = key2(secret, info) if value.startswith(PREFIX2) else key(secret, info)
    raw = base64.b64decode(value[len(PREFIX):])
    return AESGCM(k).decrypt(raw[:12], raw[12:], user.strip().lower().encode()).decode()


def open_(value, user, secret=None):
    from cryptography.exceptions import InvalidTag
    try:
        return _open(value, user, secret, INFO)
    except InvalidTag:
        return _open(value, user, secret, INFO_WRONG)      # sealed by the first quokka-worker images


def needs_sealing(value, user, secret=None):
    """True for a password to seal again: enc:v1 once Tang gave the main key, or sealed with INFO_WRONG"""
    from cryptography.exceptions import InvalidTag
    if value.startswith(PREFIX) and _main is not None:
        return True
    try:
        _open(value, user, secret, INFO)
        return False
    except InvalidTag:
        return True


def is_sealed(value):
    return isinstance(value, str) and (value.startswith(PREFIX) or value.startswith(PREFIX2))
