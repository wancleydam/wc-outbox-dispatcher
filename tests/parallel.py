"""Run only on a disposable outbox_ci installation. All outbound requests are intercepted."""
from pathlib import Path
import json
import subprocess
import sys

script = str(Path(__file__).with_name('pressure.php'))
count, workers, delay = map(int, sys.argv[1:4])
assert 1 <= workers <= 16 and 0 <= delay <= 1000000
subprocess.run(['php', script, 'seed', str(count)], check=True)
processes = [subprocess.Popen(['php', script, 'consume', str(count), str(delay)],
                              stdout=subprocess.PIPE, text=True) for _ in range(workers)]
outputs = [p.communicate()[0] for p in processes]
if any(p.returncode for p in processes):
    raise RuntimeError(outputs)
data = [json.loads(row) for row in outputs]
print(data)
elapsed = max(x['end'] for x in data) - min(x['start'] for x in data)
if sum(x['delivered'] for x in data) != count:
    raise RuntimeError('Delivery count mismatch')
print(f'workers={workers} n={count} delay_us={delay} seconds={elapsed:.3f} rate={count/elapsed:.2f}/s')
subprocess.run(['php', script, 'verify', str(count)], check=True)
