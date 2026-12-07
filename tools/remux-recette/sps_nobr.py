#!/usr/bin/env python3
"""Retire bitstream_restriction du SPS H.264 d'un MKV/MP4 produit par ffmpeg+libx264 (SPS dans avcC seulement).
Réécrit le SPS (bitstream_restriction_flag=0, champs suivants supprimés, rbsp_trailing_bits), puis complète
l'avcC par des octets nuls À LA FIN de l'avcC pour garder la taille du fichier (aucune taille EBML/atome à retoucher).
usage: sps_nobr.py in out. As a module: strip(bytes) -> (bytes, padding).
No file of the library is ever touched or versioned: only fixtures made on the fly go through here."""
import sys
def unesc(b):
    o = bytearray(); z = 0
    for x in b:
        if z >= 2 and x == 3: z = 0; continue
        o.append(x); z = z + 1 if x == 0 else 0
    return bytes(o)
def esc(b):
    o = bytearray(); z = 0
    for x in b:
        if z >= 2 and x <= 3: o.append(3); z = 0
        o.append(x); z = z + 1 if x == 0 else 0
    return bytes(o)
class BR:
    def __init__(s, b): s.b = b; s.p = 0
    def u(s, n):
        v = 0
        for _ in range(n): v = (v << 1) | ((s.b[s.p >> 3] >> (7 - (s.p & 7))) & 1); s.p += 1
        return v
    def ue(s):
        z = 0
        while s.u(1) == 0: z += 1
        return (1 << z) - 1 + (s.u(z) if z else 0)
    def se(s): s.ue()
def hrd(r):
    c = r.ue() + 1; r.u(8)
    for _ in range(c): r.ue(); r.ue(); r.u(1)
    r.u(20)
def br_flag_pos(rbsp):
    """position (en bits, après l'octet d'en-tête NAL) de bitstream_restriction_flag"""
    r = BR(rbsp); prof = r.u(8); r.u(16); r.ue()
    if prof in (100,110,122,244,44,83,86,118,128,138,139,134,135):
        cf = r.ue()
        if cf == 3: r.u(1)
        r.ue(); r.ue(); r.u(1)
        if r.u(1): raise SystemExit('scaling matrix non gérée')
    r.ue(); t = r.ue()
    if t == 0: r.ue()
    elif t == 1:
        r.u(1); r.se(); r.se()
        for _ in range(r.ue()): r.se()
    r.ue(); r.u(1); r.ue(); r.ue()
    if not r.u(1): r.u(1)
    r.u(1)
    if r.u(1): r.ue(); r.ue(); r.ue(); r.ue()
    if not r.u(1): raise SystemExit('pas de VUI')
    if r.u(1):
        if r.u(8) == 255: r.u(32)
    if r.u(1): r.u(1)
    if r.u(1):
        r.u(4)
        if r.u(1): r.u(24)
    if r.u(1): r.ue(); r.ue()
    if r.u(1): r.u(32); r.u(32); r.u(1)
    n = r.u(1)
    if n: hrd(r)
    v = r.u(1)
    if v: hrd(r)
    if n or v: r.u(1)
    r.u(1)
    return r.p
def strip(data):
    d = bytearray(data)
    n = 0; i = 0; k = 0
    while True:
        i = d.find(b'\xff\xe1', i)
        if i < 0: break
        # avcC : 01 profile compat level ff e1 len16 67...
        if i >= 4 and d[i-4] == 1 and (d[i+4] & 0x1f) == 7 and d[i+5] == d[i-3] and d[i+7] == d[i-1]:
            ln = (d[i+2] << 8) | d[i+3]; s0 = i + 4
            nal = bytes(d[s0:s0+ln]); rbsp = unesc(nal[1:])
            p = br_flag_pos(rbsp)
            if not (rbsp[p >> 3] >> (7 - (p & 7))) & 1: raise SystemExit('already without bitstream_restriction')
            bits = [(rbsp[q >> 3] >> (7 - (q & 7))) & 1 for q in range(p)] + [0, 1]
            while len(bits) % 8: bits.append(0)
            nb = bytes(int(''.join(map(str, bits[q:q+8])), 2) for q in range(0, len(bits), 8))
            new = nal[:1] + esc(nb)
            tail_start = s0 + ln
            # end of the avcC: numPPS, len16, PPS (+ optional High extension)
            q = tail_start; npps = d[q]; q += 1
            for _ in range(npps): q += 2 + ((d[q] << 8) | d[q+1])
            rest = bytes(d[tail_start:q]); k = ln - len(new)
            assert k >= 0
            blob = bytes([len(new) >> 8, len(new) & 255]) + new + rest + b'\0' * k
            d[i+2:q] = blob; n += 1; i = q
        else: i += 2
    if n != 1: raise SystemExit('avcC found %d times (expected 1)' % n)
    return bytes(d), k

if __name__ == '__main__':
    out, k = strip(open(sys.argv[1], 'rb').read())
    open(sys.argv[2], 'wb').write(out)
    print('SPS rewritten, %d bytes of padding' % k)
