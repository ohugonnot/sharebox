#!/usr/bin/env python3
"""Level A recette driver: asks the local server (serve-local.sh) the way the player does, then measures
what it really served. Usage:
  recette.py points  --port P --token T --rel PATH [--client old|new|transcode] [--n 20] [--seed 1] [--audio 0] [--keep DIR] [--fps F] [--out R.jsonl]
  recette.py drift   --port P --token T --rel PATH --client ... [--at 300]
  recette.py gop     --src FILE      (sample GOP statistics)
Clients: old = current player (keyframe lookup returns T, offset = T, start=T), new = keyframe&mode=remux first,
transcode = stream=transcode&start=T. The source file is only read (ffprobe/ffmpeg -i)."""
import argparse, json, os, random, re, sys, tempfile, time, statistics
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import numpy as np
import measure as M

def q(rel): return urlenc(rel)
def urlenc(s):
    from urllib.parse import quote
    return quote(s, safe='/')

def gop_stats(src, samples=30, seed=1):
    info = M.probe_src(src); rnd = random.Random(seed)
    dur = info['duration']; start = info['start']
    ks = []
    for i in range(samples):
        a = rnd.uniform(0, max(1, dur - 40))
        pk = M.packets(src, 'v:0', '%f%%+30' % (a + start), hashes=False)
        ks += [p['pts'] - start for p in pk if 'K' in p['flags'] and p['pts'] is not None]
    ks = sorted(set(round(k, 3) for k in ks))
    gaps = [b - a for a, b in zip(ks, ks[1:]) if b - a < 60]
    return dict(keyframes=ks, median=statistics.median(gaps) if gaps else None, max=max(gaps) if gaps else None,
                min=min(gaps) if gaps else None, start=start, duration=dur, info=info)

def choose_points(src, n, seed, gs=None):
    gs = gs or gop_stats(src, samples=24, seed=seed)
    dur = gs['duration']; ks = gs['keyframes']; rnd = random.Random(seed)
    pts = {'0': 0.0, '0.5': 0.5}
    # longest GOP seen and a pair of close keyframes
    best = None; close = None
    for a, b in zip(ks, ks[1:]):
        if b - a < 60 and (best is None or b - a > best[1] - best[0]): best = (a, b)
        if b - a < 0.2 and close is None: close = (a, b)
    if ks:
        kk = ks[len(ks) // 2]
        pts['K'] = kk; pts['K+20ms'] = kk + 0.02; pts['K-20ms'] = kk - 0.02; pts['K+1fr'] = kk + 0.042
    if best: pts['midGOP'] = (best[0] + best[1]) / 2; pts['Klongest'] = best[0]; pts['Klongest+0.3'] = best[0] + 0.3
    if close: pts['close1'] = close[0]; pts['close2'] = close[1]; pts['close+3ms'] = close[0] + 0.003
    pts['end-4'] = dur - 4; pts['end-1'] = dur - 1
    for i in range(max(0, n - len(pts))): pts['rnd%d' % i] = round(rnd.uniform(1, dur - 5), 3)
    return {k: max(0.0, v) for k, v in pts.items()}, gs

def fp_frames(path, ss, t, w=16, h=9, nmax=400):
    import subprocess
    errf = tempfile.mktemp(prefix='fp')
    cmd = M.NICE + [M.FFMPEG, '-nostdin', '-v', 'info']
    if ss: cmd += ['-ss', '%.3f' % ss]
    cmd += ['-i', path, '-map', '0:v:0', '-an', '-t', '%.3f' % t, '-vf', 'showinfo,scale=%d:%d:flags=area,format=gray' % (w, h),
            '-fps_mode', 'passthrough', '-f', 'rawvideo', 'pipe:1']
    with open(errf, 'w') as ef:
        p = subprocess.run(cmd, stdout=subprocess.PIPE, stderr=ef, timeout=300)
    ts = [float(m.group(1)) for m in re.finditer(r'pts_time:([-\d.]+)', open(errf).read())]; os.unlink(errf)
    fs = w * h; raw = p.stdout
    k = min(len(raw) // fs, len(ts), nmax)
    return [(ts[i] + (ss or 0.0), np.frombuffer(raw[i * fs:(i + 1) * fs], dtype=np.uint8).astype(np.float32)) for i in range(k)]

def fp_align(src, out, guess, win=14.0, m=40):
    """Content time of the first frame of OUT by image fingerprints (re-encoded or not)."""
    fo = fp_frames(out, 0, 4.0, nmax=m + 5)
    if len(fo) < 10: return None
    fo = fo[:m]
    fs = fp_frames(src, max(0.0, guess - win), 2 * win + 4)
    best = None
    for j in range(0, len(fs) - len(fo)):
        d = sum(float(np.abs(fo[i][1] - fs[j + i][1]).mean()) for i in range(len(fo)))
        if best is None or d < best[0]: best = (d, j)
    if best is None: return None
    j = best[1]
    # sub-frame: the frame pairs match by index; content time of out frame0 = src frame j time, out pts of frame0 = fo[0][0]
    C = fs[j][0] - fo[0][0]
    return dict(C=C, score=best[0] / len(fo))

def get_start(port, token, rel, client, T, audio, hdr):
    """Returns dict(url_qs, A, info) or dict(fallback=reason)."""
    base = '/dl/%s?p=%s' % (token, q(rel))
    if client == 'transcode':
        return dict(qs=base + '&stream=transcode&audio=%d&quality=720&start=%.3f' % (audio, T) if T > 0 else base + '&stream=transcode&audio=%d&quality=720' % audio, A=T, info=None)
    if client == 'old':
        st, j, dt = M.get_json('127.0.0.1', port, base + '&keyframe=%.1f' % T)
        pts = j.get('pts', T) if j else T
        return dict(qs=base + '&stream=remux&audio=%d&start=%.1f' % (audio, T) if T > 0 else base + '&stream=remux&audio=%d' % audio,
                    A=T, info=dict(kf=j, kf_ms=round(dt * 1000)), T_sent=round(T, 1))
    # new
    if T <= 0:
        pi = M.get_json('127.0.0.1', port, base + '&keyframe=0&mode=remux')[1]
        return dict(qs=base + '&stream=remux&audio=%d' % audio, A=(pi or {}).get('offsetPrev', 0.0), info=pi)
    st, j, dt = M.get_json('127.0.0.1', port, base + '&keyframe=%.3f&mode=remux' % T)
    if not j or not j.get('ok'): return dict(fallback='keyframe ok:false status=%s' % st, info=j)
    K = j['prev']
    return dict(qs=base + '&stream=remux&audio=%d&start=%.3f' % (audio, K), A=j['offsetPrev'], info=dict(j, kf_ms=round(dt * 1000)))

def measure_point(a, src, srcinfo, name, T, keep):
    gen = get_start(a.port, a.token, a.rel, a.client, T, a.audio, None)
    res = dict(file=a.rel, client=a.client, point=name, T=round(T, 3))
    if 'fallback' in gen:
        res.update(fallback=gen['fallback']); return res
    out = os.path.join(keep, '%s_%s_%s.mp4' % (os.path.basename(a.rel), a.client, name.replace('/', '_')))
    brate = (os.path.getsize(src) / max(1, srcinfo['duration'])) if a.client != 'transcode' else 500000
    f = M.fetch('127.0.0.1', a.port, gen['qs'], out, max_bytes=int(brate * a.secs * 1.05 + 400000), max_secs=a.maxsecs)
    res.update(status=f['status'], bytes=f['bytes'], ttfb_ms=None if f['ttfb'] is None else round(f['ttfb'] * 1000), A=round(gen['A'], 4))
    if f['status'] != 200 or f['bytes'] < 20000: return res
    if a.client != 'transcode':
        res['oracle'] = M.frame_oracle(out, a.fps or None)   # intervals between frames: 0 glued / 0 hole outside the edges
    # picture
    if a.client != 'transcode':
        al = M.align_video(src, srcinfo['start'], out, T if a.client == 'old' else T, win=16)
        if al:
            res.update(C=round(al['C'], 4), first_key=al['key'], K_content=round(al['src_rel'], 4), out_first_pts=round(al['out_pts'], 4))
    else:
        al = fp_align(src, out, T)
        if al: res.update(C=round(al['C'], 4), fp_score=round(al['score'], 2))
    if a.fps and a.barcode:
        bc = M.decode_barcode(out, a.fps, 50)
        if bc:
            cs = [n / a.fps - t for t, n in bc]
            res.update(C_barcode=round(float(np.median(cs)) - srcinfo['start'], 4), barcode_spread_ms=round((max(cs) - min(cs)) * 1000, 2), first_frame=bc[0][1])
    Cx = res.get('C', res.get('C_barcode'))
    if Cx is not None:
        res['img_err_ms'] = round((gen['A'] - Cx) * 1000, 1)
        if 'C_barcode' in res and 'C' in res: res['C_vs_barcode_ms'] = round((res['C'] - res['C_barcode']) * 1000, 2)
        sy = M.audio_sync(src, out, Cx, a.audio, dur=a.adur, src_start=srcinfo['start'])
        if sy:
            res.update(audio_global_ms=None if sy['global_ms'] is None else round(sy['global_ms'], 1), audio_median_ms=None if sy['median_ms'] is None else round(sy['median_ms'], 1),
                       audio_max_abs_ms=None if sy['max_abs_ms'] is None else round(sy['max_abs_ms'], 1), audio_step_max_ms=round(sy['step_max_ms'], 1),
                       first_sound_s=None if sy['first_sound'] is None else round(sy['first_sound'], 3), windows=len([w for w in sy['windows'] if w[2] > 25]),
                       win_data=[[round(float(w[0]), 1), round(float(w[1]), 1), round(float(w[2]), 1)] for w in sy['windows']])
    if gen.get('info'): res['info'] = gen['info']
    if not a.keepfiles: os.unlink(out)
    return res

def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('cmd'); ap.add_argument('--port', type=int, default=18081); ap.add_argument('--token', default='syn')
    ap.add_argument('--rel'); ap.add_argument('--src'); ap.add_argument('--client', default='old')
    ap.add_argument('--n', type=int, default=20); ap.add_argument('--seed', type=int, default=1)
    ap.add_argument('--audio', type=int, default=0); ap.add_argument('--keep', default='/var/tmp/sbr/out')
    ap.add_argument('--fps', type=float, default=0); ap.add_argument('--barcode', action='store_true')
    ap.add_argument('--out'); ap.add_argument('--root', default=None, help='filesystem path of the link root (for the source file)')
    ap.add_argument('--secs', type=float, default=25); ap.add_argument('--maxsecs', type=float, default=60); ap.add_argument('--adur', type=float, default=15)
    ap.add_argument('--keepfiles', action='store_true'); ap.add_argument('--only', default=None); ap.add_argument('--at', type=float, default=300)
    a = ap.parse_args()
    os.makedirs(a.keep, exist_ok=True)
    if a.cmd == 'gop':
        g = gop_stats(a.src); g.pop('keyframes'); g['info'] = {k: g['info'][k] for k in ('format',)}; print(json.dumps(g)); return
    root = a.root or ({'syn': '/var/tmp/sbr/syn', 'lib': '/home'}[a.token])
    src = os.path.join(root, a.rel)
    srcinfo = M.probe_src(src)
    M.get_json('127.0.0.1', a.port, '/dl/%s?p=%s&probe=1' % (a.token, q(a.rel)), timeout=60)  # fills probe_cache like the player
    outf = open(a.out, 'a') if a.out else sys.stdout
    if a.cmd == 'points':
        pts, gs = choose_points(src, a.n, a.seed)
        if a.only: pts = {k: v for k, v in pts.items() if k in a.only.split(',')}
        for name, T in pts.items():
            r = measure_point(a, src, srcinfo, name, T, a.keep)
            r['seed'] = a.seed
            outf.write(json.dumps(r, default=float) + '\n'); outf.flush()
    elif a.cmd == 'drift':
        T = 0.0
        gen = get_start(a.port, a.token, a.rel, a.client, T, a.audio, None)
        out = os.path.join(a.keep, 'drift_%s.mp4' % os.path.basename(a.rel))
        brate = os.path.getsize(src) / max(1, srcinfo['duration'])
        f = M.fetch('127.0.0.1', a.port, gen['qs'], out, max_bytes=int(brate * (a.at + 30) * 1.03), max_secs=600)
        res = dict(file=a.rel, client=a.client, point='drift', status=f['status'], bytes=f['bytes'], secs=round(f['total'], 1))
        od = M.probe_src(out)['duration']; res['out_duration'] = od
        al0 = M.align_video(src, srcinfo['start'], out, 0.0, win=16) if a.client != 'transcode' else None
        endt = max(0.0, od - 12)
        pk = M.packets(out, 'v:0', '%f%%+#8' % endt)
        al1 = None
        if pk and a.client != 'transcode':
            # first packet of the end window
            al1 = M.align_video(src, srcinfo['start'], out, endt + (al0['C'] if al0 else 0), win=20, out_first=pk[:4] and [dict(p, pts=p['pts']) for p in pk])
        if al0: res['C_start'] = round(al0['C'], 4)
        if al1: res['C_end'] = round(al1['C'], 4); res['video_drift_ms'] = round((al1['C'] - al0['C']) * 1000, 1)
        if al0:
            s0 = M.audio_sync(src, out, al0['C'], a.audio, dur=10, t0=0.0)
            s1 = M.audio_sync(src, out, (al1 or al0)['C'], a.audio, dur=10, t0=endt)
            res['audio_start_ms'] = None if not s0 else round(s0['median_ms'], 1)
            res['audio_end_ms'] = None if not s1 or s1['median_ms'] is None else round(s1['median_ms'], 1)
            if res['audio_start_ms'] is not None and res['audio_end_ms'] is not None:
                res['av_drift_ms'] = round(res['audio_end_ms'] - res['audio_start_ms'] - res.get('video_drift_ms', 0.0), 1)
        outf.write(json.dumps(res, default=float) + '\n'); outf.flush()
        os.unlink(out)

if __name__ == '__main__':
    main()
