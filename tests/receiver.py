"""An independent in-memory consumer model for a lost acknowledgement."""
import hashlib
import hmac
import json
from pathlib import Path
import sqlite3
import subprocess
import time
from concurrent.futures import ThreadPoolExecutor
from threading import Lock

posts = json.loads(subprocess.check_output(['php', str(Path(__file__).with_suffix('.php'))]))
assert len(posts) == 2 and posts[0]['body'] == posts[1]['body']
db = sqlite3.connect(':memory:', check_same_thread=False)
db.execute('create table inbox (store text, token text, primary key (store,token))')
db.execute('create table effects (order_id integer)')
lock = Lock()

def receive(post, now, fail=False):
    headers = post['headers']
    timestamp = headers['X-WC-Outbox-Timestamp']
    if abs(int(timestamp)-now) > 300:
        return 401
    expected = hmac.new(b'test-only-' * 5, (timestamp + '.' + post['body']).encode(), hashlib.sha256)
    if not hmac.compare_digest('v1=' + expected.hexdigest(), headers['X-WC-Outbox-Signature']):
        return 401
    body = json.loads(post['body'])
    for key, header in [('event_id', 'Event-ID'), ('event', 'Topic'), ('idempotency_key', 'Idempotency-Key')]:
        if body[key] != headers['X-WC-Outbox-' + header]:
            return 400
    with lock, db:
        row = db.execute('insert or ignore into inbox values (?,?)', (body['store_id'], body['idempotency_key']))
        if row.rowcount:
            if fail:
                raise RuntimeError('simulate crash')
            db.execute('insert into effects values (?)', (body['order_id'],))
    return 200

now = int(time.time())
p = posts[0]
assert receive(p, now + 600) == 401
assert receive(dict(p, body=p['body']+' '), now) == 401
assert receive(dict(p, headers={**p['headers'], 'X-WC-Outbox-Topic':'wrong'}), now) == 400
try:
    receive(p, now, fail=True)
except RuntimeError:
    pass
assert db.execute('select count(*) from inbox').fetchone() == (0,)
with ThreadPoolExecutor(8) as pool:
    assert list(pool.map(lambda post: receive(post, now), posts * 32)) == [200] * 64
assert db.execute('select * from effects').fetchall() == [(987,)]
print('PASS independent HMAC, stale timestamp, modified body, mismatched topic, rollback, 64 replays and one effect')
