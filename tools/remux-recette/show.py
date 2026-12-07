#!/usr/bin/env python3
import sys, json
keys = ('client','point','T','A','C','C_barcode','img_err_ms','audio_global_ms','audio_median_ms','audio_max_abs_ms','audio_step_max_ms','windows','first_sound_s','ttfb_ms','fallback','status')
for f in sys.argv[1:]:
    for l in open(f):
        try: r = json.loads(l)
        except Exception: continue
        print(' '.join('%s=%s' % (k, r[k]) for k in keys if k in r))
