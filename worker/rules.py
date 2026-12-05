"""Rules and the automatic reply, done by the worker: the mail provider may offer no Sieve, and the
worker reads every mailbox each round anyway.

Rules (per mailbox, in order): for each new email of INBOX, a rule applies when every condition it has matches
(the sender, the recipients, the subject contain a text; case and accents do not count). What it does: move the
email to a folder, mark it read, star it, give it a category. The first rule that moves wins (an email is in one
folder); the others still mark it. An email moved or marked read gives no notification.

Automatic reply (holidays): between two dates, the sender of a new unread email gets one reply every REPLY_DAYS
days, never a list, a newsletter, an automatic email, someone writing to the mailbox only in Bcc, nor one of the
categories promotions and social (RFC 3834). The replies leave from the worker, through the provider's SMTP server
with the mailbox's own sign-in (SMTP_HOST / SMTP_PORT / SMTP_SECURITY: 465 / ssl by default).

On a mail server with Sieve (Quokka says so when it saves: "sieve"), Quokka writes the same rules and automatic
reply as the mailbox's Sieve script: the server applies them as each email arrives (before its notification), and
the worker only keeps them, applying nothing.
"""
import datetime
import email.message
import email.policy
import email.utils
import json
import logging
import os
import re
import smtplib
import ssl
import unicodedata

log = logging.getLogger('worker')

MAX_RULES = 50
TEXT_MAX = 200                  # one condition
REPLY_DAYS = 7                  # one automatic reply per sender in this many days
REPLY_TEXT_MAX = 5000
NO_REPLY_CATEGORIES = ('promotions', 'social')
_ROBOT = re.compile(r'^(no-?reply|do-?not-?reply|mailer-daemon|postmaster|bounces?|notifications?|newsletter)([+._-]|$)', re.I)

SCHEMA = '''
CREATE TABLE IF NOT EXISTS rule_set (account TEXT PRIMARY KEY, rules TEXT NOT NULL, at TEXT NOT NULL DEFAULT (datetime('now')));
CREATE TABLE IF NOT EXISTS vacation (account TEXT PRIMARY KEY, data TEXT NOT NULL, at TEXT NOT NULL DEFAULT (datetime('now')));
-- the mailboxes whose rules and automatic reply the mail server applies (Sieve, written by Quokka)
CREATE TABLE IF NOT EXISTS on_sieve (account TEXT PRIMARY KEY, at TEXT NOT NULL DEFAULT (datetime('now')));
CREATE TABLE IF NOT EXISTS vacation_sent (account TEXT NOT NULL, sender TEXT NOT NULL, at TEXT NOT NULL,
    PRIMARY KEY (account, sender));
-- automatic replies to send (sort_round decides, the main loop sends with the mailbox's sign-in)
CREATE TABLE IF NOT EXISTS reply_out (id INTEGER PRIMARY KEY, account TEXT NOT NULL, message BLOB NOT NULL, rcpt TEXT NOT NULL,
    tries INTEGER NOT NULL DEFAULT 0, at TEXT NOT NULL DEFAULT (datetime('now')));
'''


def init(conn):
    conn.executescript(SCHEMA)


# ---------- rules ----------

def _plain(text):
    """lower case, no accents: "Fattura N°" and "fattura n" match"""
    text = unicodedata.normalize('NFKD', str(text or '')).encode('ascii', 'ignore').decode()
    return re.sub(r'\s+', ' ', text).strip().lower()


def clean_rules(rules, categories=()):
    """The rules as Quokka sends them → the ones that make sense (a condition and an action), else ValueError"""
    if not isinstance(rules, list) or len(rules) > MAX_RULES:
        raise ValueError('rules')
    out = []
    for r in rules:
        if not isinstance(r, dict):
            raise ValueError('rule')
        rule = {k: str(r.get(k) or '').strip()[:TEXT_MAX] for k in ('from', 'to', 'subject')}
        rule['folder'] = str(r.get('folder') or '').strip()[:300]
        rule['category'] = str(r.get('category') or '') if str(r.get('category') or '') in categories else ''
        rule['read'], rule['flag'] = bool(r.get('read')), bool(r.get('flag'))
        if rule['folder'].upper() == 'INBOX':
            rule['folder'] = ''
        if not (rule['from'] or rule['to'] or rule['subject']):
            continue                                   # no condition: it would take every email
        if not (rule['folder'] or rule['category'] or rule['read'] or rule['flag']):
            continue
        out.append(rule)
    return out


def rules_of(conn, account):
    row = conn.execute('SELECT rules FROM rule_set WHERE account = ?', (account,)).fetchone()
    try:
        return json.loads(row[0]) if row else []
    except ValueError:
        return []


def save_rules(conn, account, rules):
    conn.execute("INSERT INTO rule_set (account, rules) VALUES (?, ?) ON CONFLICT (account) "
                 "DO UPDATE SET rules = excluded.rules, at = datetime('now')", (account, json.dumps(rules)))


def headers_of(raw):
    """{from, to, subject, …} of an email's headers, decoded"""
    msg = email.message_from_bytes(raw.split(b'\r\n\r\n', 1)[0] + b'\r\n\r\n', policy=email.policy.default)
    out = {}
    for key in ('from', 'to', 'cc', 'subject', 'message-id', 'references', 'return-path', 'reply-to', 'auto-submitted',
                'precedence', 'list-id', 'list-unsubscribe', 'x-auto-response-suppress'):
        try:
            value = msg.get(key)
            out[key] = str(value) if value is not None else ''
        except Exception:                               # a header that does not parse: as it is
            out[key] = str(msg.get_all(key, [''])[0])
    return out


def actions(rules, head):
    """What the rules say for an email: {folder, category, read, flag}"""
    seen = {'from': _plain(head.get('from')), 'to': _plain(head.get('to', '') + ' ' + head.get('cc', '')),
            'subject': _plain(head.get('subject'))}
    out = {'folder': '', 'category': '', 'read': False, 'flag': False}
    for rule in rules:
        if all(_plain(rule[k]) in seen[k] for k in ('from', 'to', 'subject') if rule.get(k)):
            if rule.get('folder') and not out['folder']:
                out['folder'] = rule['folder']
            if rule.get('category') and not out['category']:
                out['category'] = rule['category']
            out['read'] = out['read'] or bool(rule.get('read'))
            out['flag'] = out['flag'] or bool(rule.get('flag'))
    return out


def on_sieve(conn, account):
    return bool(conn.execute('SELECT 1 FROM on_sieve WHERE account = ?', (account,)).fetchone())


def set_sieve(conn, account, yes):
    if yes:
        conn.execute('INSERT OR IGNORE INTO on_sieve (account) VALUES (?)', (account,))
    else:
        conn.execute('DELETE FROM on_sieve WHERE account = ?', (account,))


# ---------- the automatic reply ----------

def clean_vacation(data):
    if not isinstance(data, dict):
        raise ValueError('vacation')

    def day(value):
        value = str(value or '').strip()
        if not value:
            return ''
        datetime.date.fromisoformat(value)              # ValueError when it is not a date
        return value
    out = {'on': bool(data.get('on')), 'start': day(data.get('start')), 'end': day(data.get('end')),
           'subject': str(data.get('subject') or '').strip()[:200], 'text': str(data.get('text') or '').strip()[:REPLY_TEXT_MAX],
           'name': str(data.get('name') or '').strip()[:100]}
    if out['on'] and not out['text']:
        raise ValueError('text')
    if out['start'] and out['end'] and out['end'] < out['start']:
        raise ValueError('dates')
    return out


def vacation_of(conn, account):
    row = conn.execute('SELECT data FROM vacation WHERE account = ?', (account,)).fetchone()
    try:
        return json.loads(row[0]) if row else {'on': False}
    except ValueError:
        return {'on': False}


def save_vacation(conn, account, data):
    conn.execute("INSERT INTO vacation (account, data) VALUES (?, ?) ON CONFLICT (account) "
                 "DO UPDATE SET data = excluded.data, at = datetime('now')", (account, json.dumps(data)))
    conn.execute('DELETE FROM vacation_sent WHERE account = ?', (account,))   # a new message: everyone hears it once


def active(vac, today=None):
    today = (today or datetime.date.today()).isoformat()
    return bool(vac.get('on')) and (not vac.get('start') or vac['start'] <= today) and (not vac.get('end') or today <= vac['end'])


def _addresses(value):
    return [a.lower() for _, a in email.utils.getaddresses([value or '']) if '@' in a]


def why_not(account, head, category=''):
    """'' when this email may get the automatic reply, else why not (RFC 3834)"""
    sender = (_addresses(head.get('reply-to')) or _addresses(head.get('from')) or [''])[0]
    if not sender:
        return 'no sender'
    if sender == account.lower():
        return 'own'
    if _ROBOT.match(sender.split('@')[0]):
        return 'robot'
    if head.get('return-path', '').strip() == '<>':
        return 'bounce'
    auto = head.get('auto-submitted', '').strip().lower()
    if auto and auto != 'no':
        return 'automatic'
    if head.get('precedence', '').strip().lower() in ('bulk', 'list', 'junk'):
        return 'bulk'
    if head.get('list-id') or head.get('list-unsubscribe'):
        return 'list'
    if re.search(r'\b(all|oof)\b', head.get('x-auto-response-suppress', ''), re.I):
        return 'suppressed'
    if category in NO_REPLY_CATEGORIES:
        return 'category'
    if account.lower() not in _addresses(head.get('to', '') + ', ' + head.get('cc', '')):
        return 'not to me'                                     # Bcc, a list under another name: no
    return ''


def reply_for(conn, account, head, category='', today=None, now=None):
    """Queue the automatic reply to this email when it should get one. Returns True when queued."""
    vac = vacation_of(conn, account)
    if not active(vac, today):
        return False
    reason = why_not(account, head, category)
    if reason:
        log.info('%s: no automatic reply (%s)', account, reason)
        return False
    sender = (_addresses(head.get('reply-to')) or _addresses(head.get('from')))[0]
    now = now or datetime.datetime.now(datetime.timezone.utc)
    last = conn.execute('SELECT at FROM vacation_sent WHERE account = ? AND sender = ?', (account, sender)).fetchone()
    if last and datetime.datetime.fromisoformat(last[0]) > now - datetime.timedelta(days=REPLY_DAYS):
        return False
    msg = email.message.EmailMessage(policy=email.policy.SMTP)
    msg['From'] = email.utils.formataddr((vac.get('name') or '', account))
    msg['To'] = sender
    subject = head.get('subject', '')
    msg['Subject'] = vac.get('subject') or ('Re: ' + subject if subject else 'Re:')
    msg['Date'] = email.utils.format_datetime(now)
    msg['Message-ID'] = email.utils.make_msgid(domain=account.split('@')[-1])
    msg['Auto-Submitted'] = 'auto-replied'
    msg['X-Auto-Response-Suppress'] = 'All'
    if head.get('message-id'):
        msg['In-Reply-To'] = head['message-id']
        msg['References'] = (head.get('references', '') + ' ' + head['message-id']).strip()
    msg.set_content(vac.get('text') or '')
    conn.execute('INSERT INTO reply_out (account, message, rcpt) VALUES (?, ?, ?)', (account, msg.as_bytes(), sender))
    conn.execute('INSERT INTO vacation_sent (account, sender, at) VALUES (?, ?, ?) ON CONFLICT (account, sender) '
                 'DO UPDATE SET at = excluded.at', (account, sender, now.isoformat()))
    log.info('%s: automatic reply to %s queued', account, sender)
    return True


# ---------- sending (automatic replies, scheduled emails) ----------

def smtp_connect(acc, password):
    host = acc.get('smtp_host') or os.environ.get('SMTP_HOST')
    if not host:
        raise ValueError('SMTP_HOST is not set (the mail provider\'s SMTP server)')
    port = int(acc.get('smtp_port') or os.environ.get('SMTP_PORT', '465'))
    security = acc.get('smtp_security') or os.environ.get('SMTP_SECURITY') or ('ssl' if port == 465 else 'starttls')
    if security == 'ssl':
        smtp = smtplib.SMTP_SSL(host, port, context=ssl.create_default_context(), timeout=60)
    else:
        smtp = smtplib.SMTP(host, port, timeout=60)
        if security == 'starttls':
            smtp.starttls(context=ssl.create_default_context())
    try:
        smtp.login(acc.get('login') or acc['user'], password)
    except smtplib.SMTPNotSupportedError:
        if security != 'none':                          # only a test server on the same network goes without
            raise
    return smtp


def send_replies(conn, acc, password, connect=smtp_connect):
    """Send this mailbox's queued automatic replies. Three tries, then left out."""
    rows = conn.execute('SELECT id, message, rcpt FROM reply_out WHERE account = ? AND tries < 3', (acc['user'],)).fetchall()
    if not rows:
        return 0
    sent = 0
    try:
        smtp = connect(acc, password)
    except Exception as e:
        log.warning('%s: automatic replies: SMTP: %s: %s', acc['user'], type(e).__name__, e)
        conn.execute('UPDATE reply_out SET tries = tries + 1 WHERE account = ?', (acc['user'],))
        conn.commit()
        return 0
    try:
        for row in rows:
            try:
                smtp.sendmail(acc['user'], [row[2]], bytes(row[1]))
                conn.execute('DELETE FROM reply_out WHERE id = ?', (row[0],))
                sent += 1
            except Exception as e:
                log.warning('%s: automatic reply to %s: %s: %s', acc['user'], row[2], type(e).__name__, e)
                conn.execute('UPDATE reply_out SET tries = tries + 1 WHERE id = ?', (row[0],))
    finally:
        try:
            smtp.quit()
        except Exception:
            pass
    conn.execute('DELETE FROM reply_out WHERE tries >= 3')
    conn.commit()
    return sent


# ---------- what Quokka asks (push.Service) ----------

def handle(service, path, data, categories=()):
    """/rules {account[, rules][, sieve]} → {rules, folders}; /vacation {account[, vacation][, sieve]} → {vacation}
    sieve (when given): the mail server applies them (Quokka wrote them as Sieve), so the worker does not"""
    import inbox
    account = service.watched(data.get('account'))
    if not account:
        return 404, {'error': 'not_watched'}
    with service.conn() as c:
        init(c)
        inbox.init(c)
        if 'sieve' in data:
            set_sieve(c, account, bool(data['sieve']))
        if path == '/rules':
            if 'rules' in data:
                try:
                    save_rules(c, account, clean_rules(data['rules'], categories))
                except ValueError:
                    return 400, {'error': 'invalid'}
            folders = [f['name'] for f in inbox.folders_of(c, [account]).get(account, [])
                       if f['selectable'] and f['name'].upper() != 'INBOX']
            return 200, {'rules': rules_of(c, account), 'folders': folders}
        if 'vacation' in data:
            try:
                save_vacation(c, account, clean_vacation(data['vacation']))
            except ValueError as e:
                return 400, {'error': 'invalid', 'field': str(e)}
        vac = vacation_of(c, account)
        return 200, {'vacation': vac, 'active': active(vac)}
