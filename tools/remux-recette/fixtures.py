#!/usr/bin/env python3
"""Synthetic recette files: every frame carries its number as a 16-bit barcode (top row),
the audio is seeded pink noise + a 50 ms 1 kHz beep each second, the subtitles say their own
start time ("T=0012.000"). Usage: fixtures.py OUTDIR [name ...] [--list] [--dur 120].
Everything runs under nice/ionice. FFMPEG env var picks another ffmpeg (e.g. a container wrapper)."""
import os, subprocess, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import sps_nobr

FFMPEG = os.environ.get('FFMPEG', 'ffmpeg')
W, H, BOX = 320, 180, 20
NICE = ['nice', '-n', '10', 'ionice', '-c3']

def barcode_filter(fps_expr, vfr_drop=False):
    f = []
    for k in range(16):
        f.append("drawbox=x=%d:y=0:w=%d:h=%d:color=white:t=fill:enable='eq(mod(floor(n/%d)\\,2)\\,1)'" % (k * BOX, BOX, BOX, 2 ** k))
    # one-second flash (lower part, never read by the barcode decoder)
    f.append("drawbox=x=0:y=60:w=iw:h=80:color=white:t=fill:enable='lt(mod(t\\,1)\\,0.04)'")
    if vfr_drop:
        f.append("select='not(eq(mod(n\\,7)\\,3))'")
    return ','.join(f)

def srt(dur, path):
    def ts(s):
        ms = int(round(s * 1000)); return '%02d:%02d:%02d,%03d' % (ms // 3600000, ms // 60000 % 60, ms // 1000 % 60, ms % 1000)
    with open(path, 'w') as f:
        for i in range(1, int(dur)):
            f.write('%d\n%s --> %s\nT=%07.3f\n\n' % (i, ts(i), ts(i + 0.5), i))

def ass(dur, path):
    def ts(s):
        cs = int(round(s * 100)); return '%d:%02d:%02d.%02d' % (cs // 360000, cs // 6000 % 60, cs // 100 % 60, cs % 100)
    with open(path, 'w') as f:
        f.write('[Script Info]\nScriptType: v4.00+\nPlayResX: 320\nPlayResY: 180\n\n[V4+ Styles]\n'
                'Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n'
                'Style: Default,Arial,20,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,1,0,2,10,10,10,1\n\n[Events]\n'
                'Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n')
        for i in range(1, int(dur)):
            f.write('Dialogue: 0,%s,%s,Default,,0,0,0,,T=%07.3f\n' % (ts(i), ts(i + 0.5), i))

def audio_src(dur, seed, rate=48000):
    # amix keeps the longest input: normalize=0 keeps the levels, duration=first the length
    beep = "aevalsrc=0.5*sin(2*PI*1000*t)*lt(mod(t\\,1)\\,0.05):s=%d:d=%s" % (rate, dur)
    noise = "anoisesrc=color=pink:seed=%d:amplitude=0.25:sample_rate=%d:duration=%s" % (seed, rate, dur)
    return noise, beep

# name -> options
V = dict(fps='25', gop=10, bf=3, open=False, kf=None, vfr=False, container='mkv', audio=['ac3'],
         ts=None, adelay=None, subs=True, vcodec='libx264', nobr=False, squeeze=False, late=False)
VARIANTS = {
    'g10_b':       {},
    'g2_b':        dict(gop=2),
    'g20_b':       dict(gop=20),
    'g10_nob':     dict(bf=0),
    'g10_open':    dict(open=True),
    'kf120ms':     dict(kf='0,3,3.12,6,6.12,9.5,12,60.0,60.12'),
    'vfr':         dict(vfr=True),
    'f23976':      dict(fps='24000/1001', gop=10),
    'f60':         dict(fps='60', gop=5),
    'a_eac3':      dict(audio=['eac3']),
    'a_aac':       dict(audio=['aac']),
    'a_opus':      dict(audio=['libopus']),
    'a_dts':       dict(audio=['dca']),
    'st_m7ms':     dict(ts=-0.007),
    'st_p5':       dict(ts=5.0),
    'st_p600':     dict(ts=600.0),
    'adly300':     dict(adelay=0.3),
    'aadv200':     dict(adelay=-0.2),
    'twoaudio':    dict(audio=['ac3', 'ac3']),
    'g10_b_mp4':   dict(container='mp4', audio=['ac3']),
    'g10_nob_mp4': dict(container='mp4', bf=0, audio=['aac']),
    'st_p5_mp4':   dict(container='mp4', ts=5.0),
    'hi10':        dict(pix='yuv420p10le'),
    'g10_fast':    dict(squeeze=True),   # declares its depth, but packets 30 % tighter than the announced cadence from 5 s on (cadence guard)
}
# H.264 whose SPS declares no bitstream_restriction AND whose first second holds only keyframes: the decoder then reads
# has_b_frames=0 (ffprobe -strict strict: the level's bound), the Matroska demuxer guesses dts = pts, and a plain copy
# glues frames together (the Eyeshield 21 Kai defect). The SPS is rewritten after encoding (sps_nobr.py).
NOBR = dict(nobr=True, kf='expr:lt(t,1)', subs=False, audio=['ac3'])
for _n, _o in {'nobr_24': dict(fps='24'), 'nobr_23976': dict(fps='24000/1001'), 'nobr_25': dict(fps='25'),
               'nobr_2997': dict(fps='30000/1001'), 'nobr_30': dict(fps='30'), 'nobr_60': dict(fps='60'),
               'nobr_bf8': dict(fps='24', bf=8), 'nobr_open': dict(fps='24', open=True),
               'nobr_mp4': dict(fps='24', container='mp4'),  'nobr_vfr': dict(fps='25', vfr=True), 'nobr_fast': dict(fps='25', squeeze=True), 'nobr_late': dict(fps='24', late=True)}.items():
    VARIANTS[_n] = dict(NOBR, **_o)

def build(out, name, dur=120):
    o = dict(V); o.update(VARIANTS[name])
    ext = o['container']
    path = os.path.join(out, name + '.' + ext)
    tmp = os.path.join(out, '.work-' + name)
    os.makedirs(tmp, exist_ok=True)
    srt(dur, tmp + '/s.srt'); ass(dur, tmp + '/s.ass')
    cmd = NICE + [FFMPEG, '-nostdin', '-hide_banner', '-loglevel', 'error', '-y']
    fps = o['fps']
    cmd += ['-f', 'lavfi', '-i', 'color=c=black:s=%dx%d:r=%s:d=%d' % (W, H, fps, dur)]
    n_audio = len(o['audio'])
    for a in range(n_audio):
        noise, beep = audio_src(dur, 42 + a)
        pre = []
        if o['adelay'] is not None and a == 0:
            pre = ['-itsoffset', str(o['adelay'])]
        cmd += pre + ['-f', 'lavfi', '-i', noise, '-f', 'lavfi', '-i', beep]
    if o['subs']:
        cmd += ['-i', tmp + '/s.srt']
        if ext == 'mkv': cmd += ['-i', tmp + '/s.ass']
    cmd += ['-filter_complex', ';'.join(
        ['[0:v]%s[v]' % barcode_filter(fps, o['vfr'])] +
        ['[%d:a][%d:a]amix=inputs=2:duration=first:normalize=0[a%d]' % (1 + 2 * a, 2 + 2 * a, a) for a in range(n_audio)])]
    cmd += ['-map', '[v]']
    for a in range(n_audio): cmd += ['-map', '[a%d]' % a]
    si = 1 + 2 * n_audio
    if o['subs']:
        cmd += ['-map', '%d:s' % si]
        if ext == 'mkv': cmd += ['-map', '%d:s' % (si + 1)]
    pix = o.get('pix', 'yuv420p')
    x264 = ['open-gop=%d' % (1 if o['open'] else 0)] + (['b-pyramid=normal'] if o['nobr'] else [])
    cmd += ['-c:v', o['vcodec'], '-preset', 'veryfast', '-crf', '30', '-pix_fmt', pix, '-threads', '2',
            '-bf', str(o['bf']), '-g', str(o['gop'] * 25 if fps == '25' else int(round(o['gop'] * (24 if fps.startswith('24000') else 60)))) if not o['nobr'] else str(int(round(2 * eval(fps)))),
            '-sc_threshold', '0', '-x264-params', ':'.join(x264)]
    if o['bf'] > 0: cmd += ['-b_strategy', '0']
    if o['kf']:
        cmd += ['-force_key_frames', o['kf']]
    if o['vfr']: cmd += ['-fps_mode', 'vfr']
    for a, c in enumerate(o['audio']):
        cmd += ['-c:a:%d' % a, c]
        if c == 'dca': cmd += ['-strict', '-2']
        if c in ('ac3', 'eac3', 'dca', 'aac', 'libopus'): cmd += ['-b:a:%d' % a, '192k']
        if c == 'libopus' : cmd += ['-ar:a:%d' % a, '48000']
        if c in ('ac3', 'eac3', 'dca'): cmd += ['-ar:a:%d' % a, '48000']
    if o['subs']:
        cmd += ['-c:s', 'mov_text' if ext == 'mp4' else 'copy']
        if ext == 'mkv': cmd += ['-c:s:0', 'srt', '-c:s:1', 'ass']
    if o['ts'] is not None:
        cmd += ['-output_ts_offset', str(o['ts'])]
    cmd += ['-t', str(dur), path]
    r = subprocess.run(cmd, capture_output=True, text=True)
    for f in os.listdir(tmp): os.unlink(os.path.join(tmp, f))
    os.rmdir(tmp)
    if r.returncode != 0:
        sys.stderr.write('FAIL %s: %s\n' % (name, r.stderr[-600:]))
        return None
    if o['nobr']:
        data, _pad = sps_nobr.strip(open(path, 'rb').read())
        open(path, 'wb').write(data)
    if o['late']:
        # the picture starts 0.3 s after the sound: the first keyframe is NOT at 0 (offsetPrev of the start is positive)
        lt = path + '.late.mkv'
        r3 = subprocess.run(NICE + [FFMPEG, '-nostdin', '-v', 'error', '-y', '-strict:v', 'strict', '-itsoffset', '0.3', '-i', path, '-i', path, '-map', '0:v:0', '-map', '1:a:0',
                                    '-c', 'copy', lt], capture_output=True, text=True)
        if r3.returncode != 0: sys.stderr.write('FAIL late %s: %s\n' % (name, r3.stderr[-400:])); return None
        os.replace(lt, path)
    if o['squeeze']:
        # frames 30 % tighter than the announced cadence from 5 s on: no repair can be guaranteed there (the file is refused)
        sq = path + '.sq.mkv'
        t = lambda k: "'if(lt(%s,5000),%s,5000+(%s-5000)*0.7)'" % (k, k, k)
        r2 = subprocess.run(NICE + [FFMPEG, '-nostdin', '-v', 'error', '-y', '-i', path, '-map', '0', '-c', 'copy',
                                    '-bsf:v', 'setts=pts=%s:dts=%s' % (t('PTS'), t('DTS')), sq], capture_output=True, text=True)
        if r2.returncode != 0: sys.stderr.write('FAIL squeeze %s: %s\n' % (name, r2.stderr[-400:])); return None
        os.replace(sq, path)
    return path

if __name__ == '__main__':
    args = [a for a in sys.argv[1:] if not a.startswith('--')]
    if '--list' in sys.argv:
        print('\n'.join(VARIANTS)); sys.exit(0)
    dur = int(sys.argv[sys.argv.index('--dur') + 1]) if '--dur' in sys.argv else 120
    if '--dur' in sys.argv: args.remove(sys.argv[sys.argv.index('--dur') + 1])
    out = args[0]; os.makedirs(out, exist_ok=True)
    for name in (args[1:] or VARIANTS):
        p = build(out, name, dur)
        print(name, '->', p or 'FAILED', flush=True)
