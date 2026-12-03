"""The worker's main key, kept on no disk: a Tang server on another machine of the house is needed to rebuild it.

Tang (https://github.com/latchset/tang) answers one question, and keeps nothing about who asks: given a point X of
the curve P-521, it returns s·X, s being one of its own exchange keys. This is the McCallum-Relyea exchange, as the
`clevis` tang pin does it, written here in Python (Alpine has no clevis):

- binding (the first start): the advertisement gives the server's exchange key S = s·G; the worker makes a key pair
  c, C = c·G and keeps only C. The shared point Z = c·S wraps the main key, and c is forgotten: from now on only
  the Tang server can help to find Z again.
- recovery (each start): a new random e, X = C + e·G sent to Tang; the answer Y = s·X = s·C + s·E, and
  Z = Y − e·S (since s·E = e·S). Tang never sees C nor Z; whoever listens learns nothing either.

What is on disk (the binding file) opens nothing without the Tang server: a backup, the stolen disk or the stolen
machine (away from the house's network) give the main key away to no one. Whoever controls the running worker can
still read it from memory: so can any service that signs in to mailboxes by itself.
"""
import base64
import hashlib
import json
import os
import urllib.request

from cryptography.exceptions import InvalidSignature
from cryptography.hazmat.primitives import hashes
from cryptography.hazmat.primitives.asymmetric import ec
from cryptography.hazmat.primitives.asymmetric.utils import encode_dss_signature
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from cryptography.hazmat.primitives.kdf.hkdf import HKDF

# ---------- the curve P-521 (FIPS 186-4), affine points as (x, y), None for the point at infinity ----------
P = 2 ** 521 - 1
A = P - 3
N = 0x01fffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffa51868783bf2f966b7fcc0148f709a5d03bb5c9b8899c47aebb6fb71e91386409
G = (0x00c6858e06b70404e9cd9e3ecb662395b4429c648139053fb521f828af606b4d3dbaa14b5e77efe75928fe1dc127a2ffa8de3348b3c1856a429bf97e7e31c2e5bd66,
     0x011839296a789a3bc0045c8a5fb42c7d1bd998f54449579b446817afbd17273e662c97ee72995ef42640c550b9013fad0761353c7086a272c24088be94769fd16650)
B = 0x0051953eb9618e1c9a1f929a21a0b68540eea2da725b99b315f3b8b489918ef109e156193951ec7e937b1652c0bd3bb1bf073573df883d2c34f1ef451fd46b503f00
SIZE = 66                       # bytes of a coordinate


def on_curve(pt):
    x, y = pt
    return 0 <= x < P and 0 <= y < P and (y * y - (x * x * x + A * x + B)) % P == 0


def add(p1, p2):
    if p1 is None:
        return p2
    if p2 is None:
        return p1
    (x1, y1), (x2, y2) = p1, p2
    if x1 == x2:
        if (y1 + y2) % P == 0:
            return None
        m = (3 * x1 * x1 + A) * pow(2 * y1, -1, P) % P
    else:
        m = (y2 - y1) * pow(x2 - x1, -1, P) % P
    x3 = (m * m - x1 - x2) % P
    return x3, (m * (x1 - x3) - y1) % P


def neg(pt):
    return None if pt is None else (pt[0], (-pt[1]) % P)


def mul(k, pt):
    out = None
    while k:
        if k & 1:
            out = add(out, pt)
        pt = add(pt, pt)
        k >>= 1
    return out


def _random_scalar():
    return int.from_bytes(os.urandom(SIZE + 8), 'big') % (N - 1) + 1


# ---------- JWK ----------
def b64(data):
    return base64.urlsafe_b64encode(data).rstrip(b'=').decode()


def unb64(text):
    return base64.urlsafe_b64decode(text + '=' * (-len(text) % 4))


def jwk_of(pt):
    return {'kty': 'EC', 'crv': 'P-521', 'x': b64(pt[0].to_bytes(SIZE, 'big')), 'y': b64(pt[1].to_bytes(SIZE, 'big'))}


def point_of(jwk):
    if jwk.get('kty') != 'EC' or jwk.get('crv') != 'P-521':
        raise ValueError('not a P-521 key')
    pt = (int.from_bytes(unb64(jwk['x']), 'big'), int.from_bytes(unb64(jwk['y']), 'big'))
    if not on_curve(pt):
        raise ValueError('point not on the curve')
    return pt


def thumbprint(jwk, algorithm='sha256'):
    """RFC 7638: what Tang knows its keys by"""
    text = json.dumps({k: jwk[k] for k in ('crv', 'kty', 'x', 'y')}, separators=(',', ':'), sort_keys=True)
    return b64(hashlib.new(algorithm, text.encode()).digest())


# ---------- talking to Tang ----------
def _http(url, body=None, timeout=10):
    req = urllib.request.Request(url, data=body, method='POST' if body is not None else 'GET',
                                 headers={'Content-Type': 'application/jwk+json'} if body is not None else {})
    with urllib.request.urlopen(req, timeout=timeout) as r:      # noqa: S310 (the address is the admin's)
        return json.loads(r.read())


def advertisement(url, pin=None):
    """The server's keys, checked: the JWS must be signed by one of its signing keys (by the pinned one, if given).
    Returns (exchange key JWK, thumbprint of the signing key that signed)."""
    jws = _http(url.rstrip('/') + '/adv')
    payload = jws['payload']
    keys = json.loads(unb64(payload))['keys']
    signatures = jws.get('signatures') or [{'protected': jws.get('protected'), 'signature': jws.get('signature')}]
    signer = None
    for sig in signatures:
        header = json.loads(unb64(sig['protected']))
        if header.get('alg') != 'ES512':
            continue
        for k in keys:
            if 'verify' not in (k.get('key_ops') or []) or k.get('crv') != 'P-521':
                continue
            x, y = point_of(k)
            pub = ec.EllipticCurvePublicNumbers(x, y, ec.SECP521R1()).public_key()
            raw = unb64(sig['signature'])
            der = encode_dss_signature(int.from_bytes(raw[:SIZE], 'big'), int.from_bytes(raw[SIZE:], 'big'))
            try:
                pub.verify(der, f"{sig['protected']}.{payload}".encode(), ec.ECDSA(hashes.SHA512()))
            except InvalidSignature:
                continue
            thp = thumbprint(k)
            if pin and thp != pin:
                continue
            signer = thp
            break
        if signer:
            break
    if not signer:
        raise ValueError('the Tang advertisement is not signed' + (' by the pinned key' if pin else ''))
    exchange = [k for k in keys if k.get('alg') == 'ECMR' and 'deriveKey' in (k.get('key_ops') or [])]
    if not exchange:
        raise ValueError('the Tang server offers no exchange key')
    return exchange[0], signer


def _wrapping_key(z):
    return HKDF(algorithm=hashes.SHA256(), length=32, salt=None, info=b'quokka-worker tang').derive(z[0].to_bytes(SIZE, 'big'))


def bind(url, main_key, pin=None):
    """The binding of main_key to this Tang server: a dict to keep on disk (it opens nothing by itself)."""
    exchange, signer = advertisement(url, pin)
    s_pub = point_of(exchange)
    c = _random_scalar()
    z = mul(c, s_pub)
    nonce = os.urandom(12)
    return {'v': 1, 'url': url, 'kid': thumbprint(exchange), 'signer': signer, 'client': jwk_of(mul(c, G)),
            'server': {k: exchange[k] for k in ('kty', 'crv', 'x', 'y')},
            'wrapped': b64(nonce + AESGCM(_wrapping_key(z)).encrypt(nonce, main_key, b'quokka-worker'))}


def recover(binding, timeout=10):
    """The main key again, asking the Tang server: ValueError if the answer does not open it, OSError if unreachable."""
    c_pub, s_pub = point_of(binding['client']), point_of(binding['server'])
    e = _random_scalar()
    x = add(c_pub, mul(e, G))
    answer = _http(binding['url'].rstrip('/') + '/rec/' + binding['kid'], json.dumps(jwk_of(x)).encode(), timeout)
    z = add(point_of(answer), neg(mul(e, s_pub)))
    raw = unb64(binding['wrapped'])
    try:
        return AESGCM(_wrapping_key(z)).decrypt(raw[:12], raw[12:], b'quokka-worker')
    except Exception:
        raise ValueError('the Tang server answered, but not with the key this was bound to')


def load_or_bind(path, url, pin=None):
    """The main key: from the binding file through Tang; at the first start a new key is made and bound."""
    if os.path.exists(path):
        with open(path, encoding='utf-8') as f:
            binding = json.load(f)
        if binding.get('url') != url:
            binding['url'] = url               # the same server at a new address: the keys say if it is the same
        return recover(binding), binding, False
    main_key = os.urandom(32)
    binding = bind(url, main_key, pin)
    tmp = path + '.new'
    with open(tmp, 'w', encoding='utf-8') as f:
        json.dump(binding, f)
    os.chmod(tmp, 0o600)
    os.replace(tmp, path)
    return main_key, binding, True
