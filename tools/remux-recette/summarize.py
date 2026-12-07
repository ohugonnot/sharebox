#!/usr/bin/env python3
"""summarize.py RESULTS.jsonl... : one line per (file, client): points, image error and sound error (max / median), fallbacks."""
import sys, json, statistics, collections
rows = collections.defaultdict(list)
for f in sys.argv[1:]:
    for l in open(f):
        try: r = json.loads(l)
        except Exception: continue
        if r.get('point') == 'drift': continue
        rows[(r['file'], r['client'])].append(r)
def med(x): return round(statistics.median(x), 1) if x else None
print('%-62s %-9s %3s %4s %9s %9s %8s %8s %6s' % ('file', 'client', 'n', 'ok', 'img max', 'img med', 'snd max', 'step max', 'fallb'))
for (file, client), rs in sorted(rows.items()):
    ok = [r for r in rs if 'img_err_ms' in r]
    img = [abs(r['img_err_ms']) for r in ok]
    snd = [r['audio_max_abs_ms'] for r in ok if r.get('audio_max_abs_ms') is not None]
    stp = [r['audio_step_max_ms'] for r in ok if r.get('audio_step_max_ms') is not None]
    fb = len([r for r in rs if 'fallback' in r])
    print('%-62s %-9s %3d %4d %9s %9s %8s %8s %6d' % (file[-62:], client, len(rs), len(ok), max(img) if img else None, med(img), max(snd) if snd else None, max(stp) if stp else None, fb))
