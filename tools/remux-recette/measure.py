#!/usr/bin/env python3
"""Measurement library for the remux recette (level A: the stream really served, no browser).
Needs numpy (python3 -m venv + pip install numpy). Sign convention everywhere:
  img_err_ms  = announced content time at stream t=0, minus real one, in ms (>0 : displayed ahead of the real picture)
  audio_late_ms = how much the sound is behind the picture (>0 : late, <0 : early), per 2 s window and global.
All ffmpeg/ffprobe calls run under nice/ionice. Source files are only ever read."""
import json, os, subprocess, sys, time, http.client, urllib.parse, re, statistics
import numpy as np

FFMPEG = os.environ.get('FFMPEG', 'ffmpeg')
FFPROBE = os.environ.get('FFPROBE', 'ffprobe')
NICE = ['nice', '-n', '10', 'ionice', '-c3']

def run(cmd, timeout=120, text=True, nice=True):
    r = subprocess.run((NICE if nice else []) + cmd, capture_output=True, text=text, timeout=timeout)
    return r

def probe_src(path):
    r = run([FFPROBE, '-v', 'error', '-show_entries',
             'format=start_time,duration,format_name,size,bit_rate:stream=index,codec_type,codec_name,pix_fmt,profile,has_b_frames,avg_frame_rate,r_frame_rate,start_time',
             '-of', 'json', path])
    j = json.loads(r.stdout)
    j['start'] = float(j['format'].get('start_time') or 0)
    j['duration'] = float(j['format'].get('duration') or 0)
    return j

def packets(path, stream='v:0', interval=None, hashes=True, count=None, timeout=300):
    """ffprobe packets (abs source timestamps), optional md5 of each packet payload."""
    cmd = [FFPROBE, '-v', 'error', '-select_streams', stream]
    if interval: cmd += ['-read_intervals', interval]
    ent = 'packet=pts_time,dts_time,flags,size,duration_time' + (',data_hash' if hashes else '')
    cmd += ['-show_entries', ent]
    if hashes: cmd += ['-show_data_hash', 'md5']
    cmd += ['-of', 'json', path]
    r = run(cmd, timeout=timeout)
    try: p = json.loads(r.stdout).get('packets', [])
    except Exception: p = []
    out = []
    for x in p:
        out.append(dict(pts=float(x['pts_time']) if x.get('pts_time') not in (None, 'N/A') else None,
                        dts=float(x['dts_time']) if x.get('dts_time') not in (None, 'N/A') else None,
                        flags=x.get('flags', ''), size=int(x.get('size', 0)), hash=x.get('data_hash')))
    return out[:count] if count else out

def fetch(host, port, path_qs, outfile, max_bytes=None, max_secs=60, headers=None):
    """GET and write to outfile until max_bytes or max_secs. Returns dict(status, bytes, ttfb, total, body_head)."""
    t0 = time.time()
    c = http.client.HTTPConnection(host, port, timeout=max_secs + 10)
    c.request('GET', path_qs, headers=headers or {})
    r = c.getresponse()
    ttfb = None; n = 0
    with open(outfile, 'wb') as f:
        while True:
            try: b = r.read(65536)
            except Exception: break
            if not b: break
            if ttfb is None: ttfb = time.time() - t0
            f.write(b); n += len(b)
            if (max_bytes and n >= max_bytes) or time.time() - t0 > max_secs: break
    st = r.status
    c.close()
    return dict(status=st, bytes=n, ttfb=ttfb, total=time.time() - t0)

def get_json(host, port, path_qs, timeout=15):
    c = http.client.HTTPConnection(host, port, timeout=timeout)
    t0 = time.time()
    c.request('GET', path_qs)
    r = c.getresponse(); body = r.read().decode('utf8', 'replace')
    c.close()
    try: j = json.loads(body)
    except Exception: j = None
    return r.status, j, time.time() - t0

# ---- picture ---------------------------------------------------------------
def align_video(src, src_start, out, guess_rel, win=8.0, nmatch=4, out_first=None):
    """Find, in the SOURCE, the packet whose payload equals the first packet of OUT (video was copied).
    guess_rel: expected content time (player time). Returns dict(C, src_rel, out_pts, matched) with
    C = content time of stream t=0 (= source_rel_pts - out_pts)."""
    op = out_first or packets(out, 'v:0', '%+#' + str(nmatch + 2))
    op = [p for p in op if p['hash']][:nmatch]
    if not op: return None
    a = max(0.0, guess_rel - win + src_start)
    sp = packets(src, 'v:0', '%f%%+%f' % (a, 2 * win))
    # output order == source decode order
    hs = [p['hash'] for p in sp]
    for j in range(len(sp)):
        if hs[j] == op[0]['hash'] and all(j + k < len(sp) and hs[j + k] == op[k]['hash'] for k in range(len(op))):
            # presentation time of that frame: the packet pts
            sp_pts = sp[j]['pts']
            return dict(src_rel=sp_pts - src_start, out_pts=op[0]['pts'], C=(sp_pts - src_start) - op[0]['pts'],
                        matched=len(op), src_dts=sp[j]['dts'], key='K' in sp[j]['flags'])
    return None

def decode_barcode(out, fps, nframes=50, skip=0):
    """16-bit barcode (top row, 20 px boxes, 320x180) of the first frames of OUT; returns [(pts, n)]."""
    errf = out + '.showinfo.txt'
    with open(errf, 'w') as ef:
        p = subprocess.run(NICE + [FFMPEG, '-nostdin', '-v', 'info', '-i', out, '-map', '0:v:0', '-an', '-vf', 'showinfo,scale=320:180,format=gray',
                                   '-frames:v', str(nframes + skip), '-f', 'rawvideo', '-fps_mode', 'passthrough', 'pipe:1'],
                           stdout=subprocess.PIPE, stderr=ef)
    raw = p.stdout
    ts = [float(m.group(1)) for m in re.finditer(r'pts_time:([-\d.]+)', open(errf).read())]
    os.unlink(errf)
    fs = 320 * 180
    res = []
    for i in range(min(len(raw) // fs, len(ts))):
        if i < skip: continue
        f = np.frombuffer(raw[i * fs:(i + 1) * fs], dtype=np.uint8).reshape(180, 320)
        bits = [1 if f[10, k * 20 + 10] > 128 else 0 for k in range(16)]
        n = sum(b << k for k, b in enumerate(bits))
        res.append((ts[i], n))
    return res

def frame_oracle(path, fps=None, tail=8, lead=1):
    """Interval oracle of a produced video stream: sorted pts of the frames, intervals classed against the nominal period.
    normal = within 2.1 ms of 1/fps; glued = under a quarter period (two frames nearly on the same instant); hole = over 1.5 period.
    Edges (the first `lead` intervals, the last `tail`: a `-t` cut leaves the last frames of display order out) are counted apart:
    glued_inner / holes_inner are what must be 0. Also dts > pts and non monotone dts (decode order)."""
    cmd = [FFPROBE, '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=avg_frame_rate:packet=pts_time,dts_time', '-of', 'json', path]
    j = json.loads(run(cmd, timeout=300).stdout)
    pk = [p for p in j.get('packets', []) if p.get('pts_time') not in (None, 'N/A')]
    if fps is None:
        a, b = j['streams'][0]['avg_frame_rate'].split('/'); fps = int(a) / int(b)
    fr = 1.0 / fps
    pts = sorted(float(p['pts_time']) for p in pk)
    d = [y - x for x, y in zip(pts, pts[1:])]
    inner = d[lead:max(lead, len(d) - tail)]
    dts = [float(p['dts_time']) for p in pk if p.get('dts_time') not in (None, 'N/A')]
    return dict(frames=len(pk), normal=sum(1 for x in d if abs(x - fr) <= 0.0021), glued=sum(1 for x in d if x < 0.25 * fr),
                holes=sum(1 for x in d if x > 1.5 * fr), glued_inner=sum(1 for x in inner if x < 0.25 * fr),
                holes_inner=sum(1 for x in inner if x > 1.5 * fr),
                dts_gt_pts=sum(1 for p in pk if p.get('dts_time') not in (None, 'N/A') and float(p['dts_time']) > float(p['pts_time']) + 1e-9),
                dts_non_monotone=sum(1 for x, y in zip(dts, dts[1:]) if y <= x))

# ---- sound -----------------------------------------------------------------
def decode_audio(path, ss=None, t=None, stream='a:0', resync=False, rate=8000):
    cmd = [FFMPEG, '-nostdin', '-v', 'error']
    if ss is not None and ss > 0: cmd += ['-ss', '%.3f' % ss]   # -ss 0 trims a whole frame when start_time < 0
    cmd += ['-i', path]
    if t is not None: cmd += ['-t', '%.3f' % t]
    cmd += ['-map', '0:' + stream]
    af = 'aresample=async=1:first_pts=0' if resync else None
    if af: cmd += ['-af', af]
    cmd += ['-ac', '1', '-ar', str(rate), '-f', 'f32le', 'pipe:1']
    r = subprocess.run(NICE + cmd, capture_output=True, timeout=300)
    return np.frombuffer(r.stdout, dtype=np.float32)

def xcorr_lag(ref, seg, max_lag, rate=8000):
    """GCC-PHAT: where does `seg` best match inside `ref`? Whitened (all frequencies weigh the same), so the
    periodic 1 kHz beeps cannot hide the noise peak. Returns (position_seconds, confidence = peak / std of the rest)."""
    n = len(seg)
    if n < rate or len(ref) < n: return None, 0.0
    nfft = 1 << int(np.ceil(np.log2(len(ref) + n)))
    X = np.fft.rfft(ref - ref.mean(), nfft); Y = np.fft.rfft(seg - seg.mean(), nfft)
    R = X * np.conj(Y)
    R = R / (np.abs(R) + 1e-9 * np.abs(R).max())
    f = np.fft.rfftfreq(nfft, 1.0 / rate)
    R[(f < 150) | (f > 0.46 * rate)] = 0
    cc = np.fft.irfft(R, nfft)[:len(ref) - n + 1]
    i = int(np.argmax(cc)); peak = cc[i]
    w = max(1, int(0.004 * rate))
    rest = np.concatenate([cc[:max(0, i - w)], cc[i + w + 1:]])
    conf = float(peak / (rest.std() + 1e-12)) if len(rest) else 0.0
    if 0 < i < len(cc) - 1:
        a, b, c = cc[i - 1], cc[i], cc[i + 1]
        d = (a - 2 * b + c); frac = 0.5 * (a - c) / d if d != 0 else 0.0
    else: frac = 0.0
    return ((i + frac) / rate - max_lag, conf)

def audio_sync(src, out, C, a_idx=0, dur=15.0, win=2.0, rate=8000, t0=0.0, src_start=0.0):
    """Per-window delay of the OUT sound versus the SOURCE sound, in the content timeline C.
    t0: first out time analysed. Returns dict(global_ms, windows=[(t, ms, conf)], step_max_ms, first_sound)."""
    if C + t0 < 0.4: t0 = 0.4 - C   # no source sound before content 0: start where there is something to compare
    o = decode_audio(out, ss=t0, t=dur, resync=True, rate=rate)
    if len(o) < rate: return None
    pad = 0.6
    s_from = C + t0 - pad
    s_off = max(0.0, s_from)
    # resync: a source audio track that starts late (+300 ms) is padded with silence like the output's, so index 0 is time 0
    s = decode_audio(src, ss=s_off, t=dur + 2 * pad + (0 if s_from >= 0 else s_from), stream='a:%d' % a_idx, rate=rate, resync=True)
    # first non-silent sample of out
    nz = np.where(np.abs(o) > 0.002)[0]
    first_sound = float(nz[0] / rate) + t0 if len(nz) else None
    wins = []
    pre = int(round((C + t0 - s_off) * rate))   # position of content (C+t0) inside s
    def one(a, b):
        seg = o[a:b]
        lo = pre + a - int(pad * rate); hi = pre + b + int(pad * rate)
        lo2 = max(lo, 0); hi2 = min(hi, len(s))
        ref = s[lo2:hi2]
        if len(ref) < (b - a) or np.abs(seg).max() < 0.003: return None, 0.0
        left = (pre + a) - lo2  # index of the expected position in ref
        lag, conf = xcorr_lag(ref, seg, 0, rate)
        if lag is None: return None, 0.0
        return lag - left / rate, conf
    # careful: xcorr_lag returned index/rate - 0 ; subtract the expected index
    step = int(win * rate)
    for a in range(0, len(o) - step + 1, step):
        lag, conf = one(a, a + step)
        if lag is not None: wins.append((a / rate + t0, -lag * 1000.0, conf))   # content later in ref => out early? see doc
    glob, gconf = one(0, len(o) - len(o) % rate) if len(o) >= rate else (None, 0)
    ms = [w[1] for w in wins if w[2] > 25]
    steps = [abs(ms[i + 1] - ms[i]) for i in range(len(ms) - 1)]
    return dict(global_ms=None if glob is None else -glob * 1000.0, windows=wins,
                step_max_ms=max(steps) if steps else 0.0, median_ms=statistics.median(ms) if ms else None,
                max_abs_ms=max(abs(x) for x in ms) if ms else None, first_sound=first_sound)

# ---- subtitles -------------------------------------------------------------
def parse_vtt(txt):
    cues = []
    for m in re.finditer(r'(?:(\d+):)?(\d\d):(\d\d)\.(\d{3}) --> (?:(\d+):)?(\d\d):(\d\d)\.(\d{3})[^\n]*\n(.*?)(?:\n\n|\Z)', txt, re.S):
        h = int(m.group(1) or 0)
        st = h * 3600 + int(m.group(2)) * 60 + int(m.group(3)) + int(m.group(4)) / 1000
        cues.append((st, m.group(9).strip()))
    return cues

def sub_check(host, port, base_qs, src, src_start, sidx, nsyn_text=True):
    """VTT served for subtitle=sidx versus the source subtitle packets. Returns max abs error in ms and, for synthetic
    files (text 'T=0012.000'), versus the text's own time."""
    st, _, _ = 0, None, 0
    c = http.client.HTTPConnection(host, port, timeout=60)
    c.request('GET', base_qs + '&subtitle=%d' % sidx); r = c.getresponse(); txt = r.read().decode('utf8', 'replace'); c.close()
    cues = parse_vtt(txt)
    pk = packets(src, 's:%d' % sidx, hashes=False)
    ts = sorted(p['pts'] - src_start for p in pk if p['pts'] is not None)
    errs = []
    for (st, text), t in zip(cues, ts): errs.append(abs(st - t) * 1000)
    own = []
    for st, text in cues:
        m = re.search(r'T=(\d+\.\d+)', text)
        if m: own.append(abs(st - float(m.group(1))) * 1000)
    return dict(cues=len(cues), packets=len(ts), max_vs_packets_ms=max(errs) if errs else None,
                max_vs_text_ms=max(own) if own else None, status=r.status)
