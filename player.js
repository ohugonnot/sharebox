var PlayerSeek = (function() {
    // Merges a burst of seek requests into one commit on the last target.
    function createCoalescer(o) {
        var timer = null, target = null, delay = 0, held = false;
        function arm() {
            if (timer !== null) o.clearTimer(timer);
            timer = o.setTimer(function() {
                timer = null;
                var t = target; target = null;
                o.commit(t);
            }, delay);
        }
        return {
            request: function(t, delayMs) {
                if (typeof t !== 'number' || isNaN(t)) return;
                target = t; delay = delayMs;
                if (!held) arm();
            },
            // While held (bar drag) nothing fires; release() arms the timer if a target waits.
            hold: function() {
                held = true;
                if (timer !== null) { o.clearTimer(timer); timer = null; }
            },
            release: function() { held = false; if (target !== null) arm(); },
            cancel: function() {
                if (timer !== null) { o.clearTimer(timer); timer = null; }
                target = null;
            },
            pending: function() { return target; }
        };
    }
    function clampTarget(t, duration, endMargin) {
        var max = duration - endMargin;
        return Math.max(0, Math.min(max > 0 ? max : 0, t));
    }
    // Chained relative jumps start from the waiting target, not from the playhead.
    function relativeTarget(pending, current, delta, duration, endMargin) {
        var base = pending !== null ? pending : current;
        var t = clampTarget(base + delta, duration, endMargin);
        return delta > 0 && t < base ? base : t; // never move backwards on a forward jump
    }
    // Remux (video copy) starts on a keyframe. mode: server's STREAM_REMUX_MODE; flag: localStorage sb_remux
    // ('1' opt-in, '0' opt-out, anything else = unset). off never; optin only on '1'; on unless '0'.
    function resolveRemux(mode, flag) {
        if (mode === 'on') return flag !== '0';
        if (mode === 'optin') return flag === '1';
        return false;
    }
    // Which keyframe of the server's answer {prev,next,offsetPrev,offsetNext} to start on. Slider and resume: the
    // previous one (a little before, never after). Forward relative jump from `forwardFrom`: if the previous
    // keyframe is not past the position we jump from (a +10 s inside a 10.4 s GOP), take the next one.
    function pickKeyframe(info, forwardFrom) {
        if (!info || typeof info.prev !== 'number') return null;
        var useNext = typeof forwardFrom === 'number' && typeof info.next === 'number' && typeof info.offsetNext === 'number'
            && info.prev <= forwardFrom + 0.5;
        var pick = useNext ? {start: info.next, offset: info.offsetNext, which: 'next'} : {start: info.prev, offset: info.offsetPrev, which: 'prev'};
        // A forward jump must not go back: the next keyframe is unknown (a GOP longer than the server's window) and the
        // previous one is behind the position we jump from. null = the caller transcodes from the asked time instead.
        if (typeof forwardFrom === 'number' && pick.start < forwardFrom - 1.0) return null;
        return pick;
    }
    // Remux start waiting for its keyframe: the old stream is paused but keeps its currentTime, so the player's
    // offset is chosen to make realTime() (offset + currentTime) equal the asked time t until the answer comes.
    function waitOffset(t, currentTime) { return t - (typeof currentTime === 'number' && isFinite(currentTime) ? currentTime : 0); }
    // A seek that fires on a paused player is dropped (the viewer paused), except when the player paused itself to wait for a keyframe.
    function shouldDropCommit(paused, remuxWait) { return !!paused && !remuxWait; }
    // Why the remux cannot carry this file ('' = it can): shown to the viewer who asks for it.
    function remuxRefusal(d, o) {
        o = o || {};
        if (!d || typeof d.videoCodec !== 'string' || d.videoCodec.toLowerCase() !== 'h264') return 'vidéo non H.264';
        if (['yuv420p', 'yuvj420p'].indexOf(d.pixFmt || '') === -1) return 'format d\u2019image non compatible';
        if (/10|4:2:2|4:4:4|422|444/.test(d.profile || '')) return 'vidéo 10 bits ou 4:2:2/4:4:4';
        if (o.hls) return 'lecture HLS (iPhone, iPad)'; // Safari iOS plays HLS: a fragmented MP4 without Range is cut there
        if (typeof d.videoDelay !== 'number') return 'décalage vidéo inconnu';
        if (['smpte2084', 'arib-std-b67', 'smpte428'].indexOf(d.colorTransfer || '') !== -1) return 'vidéo HDR';
        // Stream copy re-bases the video track on its own first dts: a video that starts later than the sound
        // (dts of its first frame = start - delay) would come out late by the difference. Measured: 125 ms.
        var a = (d.audio || [])[o.audioIdx || 0];
        if (a && (typeof a.start !== 'number' || typeof d.videoStart !== 'number')) return 'calage image/son inconnu';
        if (a && (d.videoStart - d.videoDelay) - a.start > 0.04) return 'image en retard sur le son';
        if (o.maxKbps > 0 && (typeof d.bitrate !== 'number' || d.bitrate <= 0)) return 'débit inconnu';
        if (o.maxKbps > 0 && d.bitrate > o.maxKbps) return 'débit trop élevé (' + (d.bitrate / 1000).toFixed(1).replace('.', ',') + ' Mb/s, plafond ' + (o.maxKbps / 1000).toFixed(1).replace('.', ',') + ' Mb/s)';
        if (o.burnSub >= 0) return 'sous-titres incrustés';
        if (o.filter && o.filter !== 'none') return 'filtre vidéo actif';
        return '';
    }
    // Can the remux carry this file? H.264 8-bit 4:2:0 (browsers refuse Hi10P/4:2:2/4:4:4), a known video delay,
    // source bitrate under the ceiling, no burnt-in subtitle, no video filter. Anything else transcodes.
    function remuxEligible(d, o) { return remuxRefusal(d, o) === ''; }
    // Three network stalls within 60 s: the remux sends the source bitrate, the viewer's line cannot follow.
    function remuxShouldFallback(stallTimes, now) {
        var recent = (stallTimes || []).filter(function(t) { return now - t <= 60000; });
        return recent.length >= 3;
    }
    return { createCoalescer: createCoalescer, clampTarget: clampTarget, relativeTarget: relativeTarget,
             resolveRemux: resolveRemux, pickKeyframe: pickKeyframe, waitOffset: waitOffset, shouldDropCommit: shouldDropCommit, remuxEligible: remuxEligible, remuxRefusal: remuxRefusal, remuxShouldFallback: remuxShouldFallback };
})();
if (typeof module === 'object' && module.exports) module.exports = PlayerSeek;
// ?remux=1|0 in the URL writes the opt-in flag (to switch it on a phone without a console).
(function() {
    try {
        var m = typeof location !== 'undefined' && /[?&]remux=([01])(?:&|$)/.exec(location.search);
        if (m) localStorage.setItem('sb_remux', m[1]);
    } catch (e) {}
})();
var REMUX_MODE = typeof PLAYER_CONFIG !== 'undefined' && PLAYER_CONFIG.remuxMode ? PLAYER_CONFIG.remuxMode : 'off';
var REMUX_MAX_KBPS = typeof PLAYER_CONFIG !== 'undefined' && typeof PLAYER_CONFIG.remuxMaxKbps === 'number' ? PLAYER_CONFIG.remuxMaxKbps : 12000;
var REMUX_ENABLED = (function() { try { return PlayerSeek.resolveRemux(REMUX_MODE, localStorage.getItem('sb_remux')); } catch (e) { return false; } })();
function plog(tag, msg, data) {
    var ts = new Date().toLocaleTimeString('fr-FR', {hour:'2-digit',minute:'2-digit',second:'2-digit',fractionalSecondDigits:1});
    if (data !== undefined) console.log('%c[' + ts + '] %c' + tag + '%c ' + msg, 'color:#888', 'color:#f0a030;font-weight:bold', 'color:inherit', data);
    else console.log('%c[' + ts + '] %c' + tag + '%c ' + msg, 'color:#888', 'color:#f0a030;font-weight:bold', 'color:inherit');
}
(function() {
    if (typeof document === 'undefined') return;
    // ── DOM ──────────────────────────────────────────────────────────────────
    var player      = document.getElementById('player');
    var hintWrap    = document.getElementById('hint');
    var hintText    = hintWrap.querySelector('.player-hint-text');
    var hint = {
        get textContent() { return hintText.textContent; },
        set textContent(v) { hintText.textContent = v; },
        get className()    { return hintWrap.className; },
        set className(v)   { hintWrap.className = v; }
    };
    var ctrlRow     = document.getElementById('ctrl-row');
    var playBtn     = document.getElementById('play-btn');
    var muteBtn     = document.getElementById('mute-btn');
    var volSlider   = document.getElementById('vol-slider');
    var speedBtn    = document.getElementById('speed-btn');
    var fsBtn       = document.getElementById('fs-btn');
    var zoomBtn     = document.getElementById('zoom-btn');
    var pipBtn      = document.getElementById('pip-btn');
    var modeBtn     = null;
    var seekBar     = document.getElementById('seek-bar');
    var seekFill    = document.getElementById('seek-fill');
    var seekThumb   = document.getElementById('seek-thumb');
    var seekBuffered= document.getElementById('seek-buffered');
    var seekTooltip = document.getElementById('seek-tooltip');
    var timeCurrent = document.getElementById('time-current');
    var timeTotal   = document.getElementById('time-total');
    var trackBar    = document.getElementById('track-bar');
    var playerCard  = player.closest('.player-card') || player.parentNode;
    var playerCtrl  = document.querySelector('.player-controls');
    var isVideo     = PLAYER_CONFIG.isVideo;
    var SEEK_DEBOUNCE_MS = Math.max(600, PLAYER_CONFIG.seekDebounceMs || 0);
    var SEEK_STEP_DEBOUNCE_MS = 800;
    var SEEK_END_MARGIN_S = 2;
    var base        = PLAYER_CONFIG.baseUrl;
    var pp          = PLAYER_CONFIG.pp;
    var episodeNav  = PLAYER_CONFIG.episodeNav;
    var watchPath   = PLAYER_CONFIG.watchPath  || null;
    var watchCsrf   = PLAYER_CONFIG.watchCsrf  || null;
    var watchMarked = false;
    var sessionStartedAt = Date.now();
    var firstPlayingEmitted = false;

    // ── Telemetry (fire-and-forget) ──────────────────────────────────────────
    // Émet les événements client clés vers /share/ctrl.php?cmd=stream_event
    // pour aggregation côté serveur (data/telemetry.log au format JSONL).
    // Désactivé si watchCsrf absent (anonyme / non logué).
    function sendTelemetry(event, data) {
        if (!watchCsrf) return;
        try {
            var body = Object.assign({
                event: event,
                file_token: base + (pp || ''),
                csrf_token: watchCsrf
            }, data || {});
            fetch('/share/ctrl.php?cmd=stream_event', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify(body),
                keepalive: true
            }).catch(function(){});
        } catch (e) {}
    }

    // ── Icônes SVG ───────────────────────────────────────────────────────────
    var svgPlay   = '<svg width="13" height="13" viewBox="0 0 24 24" fill="currentColor"><polygon points="5 3 19 12 5 21 5 3"/></svg>';
    var svgPause  = '<svg width="13" height="13" viewBox="0 0 24 24" fill="currentColor"><rect x="6" y="4" width="4" height="16"/><rect x="14" y="4" width="4" height="16"/></svg>';
    var svgVol    = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M19.07 4.93a10 10 0 0 1 0 14.14M15.54 8.46a5 5 0 0 1 0 7.07"/></svg>';
    var svgMute   = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><line x1="23" y1="9" x2="17" y2="15"/><line x1="17" y1="9" x2="23" y2="15"/></svg>';
    var svgFs     = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 3H5a2 2 0 0 0-2 2v3m18 0V5a2 2 0 0 0-2-2h-3m0 18h3a2 2 0 0 0 2-2v-3M3 16v3a2 2 0 0 0 2 2h3"/></svg>';
    var svgFsExit = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 3v3a2 2 0 0 1-2 2H3m18 0h-3a2 2 0 0 1-2-2V3m0 18v-3a2 2 0 0 1 2-2h3M3 16h3a2 2 0 0 1 2 2v3"/></svg>';

    // ── Click handlers épisodes ─────────────────────────────────────────────
    document.querySelectorAll('.ep-prev').forEach(function(btn) { btn.addEventListener('click', function(e) { e.preventDefault(); navigateEpisode('prev'); }); });
    document.querySelectorAll('.ep-next').forEach(function(btn) { btn.addEventListener('click', function(e) { e.preventDefault(); navigateEpisode('next'); }); });

    // ── Zoom vidéo ──────────────────────────────────────────────────────────
    var zoomModes  = ['contain', 'cover', 'fill'];
    var zoomLabels = ['Fit', 'Fill', 'Stretch'];
    var zoomIndex  = 0;

    // ── État partagé ──────────────────────────────────────────────────────────
    var S = {
        step: 'native', confirmed: '',   // machine d'état stream
        offset: 0,      duration: 0,     // position et durée totale
        audioIdx: 0,    quality: 720,    filter: 'none',  burnSub: -1,  isMP4: false,  isMKV: false,
        speed: 1,
        dragging: false, seekPending: false, rafPending: false,
        hasFailed: false, stallCount: 0, failRetries: 0,
        videoHeight: 0, startGen: 0,
        keyframeAbort: null, remuxStalls: [], seekFrom: null, lastStartAt: 0, remuxWait: false, preBurnMode: '', tmpMode: '', pageSticky: false, transientFalls: 0, waitPlayed: false, waitUserPaused: false,
        dlStop: null,   // position kept while the playback is stopped by a click on Télécharger (null = not stopped)
        // timers
        fsHideTimer: null, videoWidthTimer: null,
        failRetryTimer: null, stallTimer: null, stallInterval: null,
        autoNextTimer: null, positionSaveInterval: null
    };

    var seekCo = PlayerSeek.createCoalescer({
        commit: function(t) { commitSeek(t); },
        setTimer: function(fn, ms) { return setTimeout(fn, ms); },
        clearTimer: function(id) { clearTimeout(id); }
    });

    // ── localStorage (try/catch : private browsing peut throw) ───────────────
    function lsGet(k, def) { try { var v = localStorage.getItem(k); return v !== null ? v : def; } catch(e) { return def; } }
    function lsSet(k, v)   { try { localStorage.setItem(k, v); } catch(e) {} }

    // AbortController pour cleanup SPA — tous les listeners document/window passent par _ac
    var _ac = typeof AbortController !== 'undefined' ? new AbortController() : null;
    var _sig = _ac ? { signal: _ac.signal } : {};

    // ── Utilitaires ───────────────────────────────────────────────────────────
    function fmtTime(s) {
        s = Math.max(0, Math.floor(s));
        var h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), sec = s % 60;
        if (h > 0) return h + ':' + (m < 10 ? '0' : '') + m + ':' + (sec < 10 ? '0' : '') + sec;
        return m + ':' + (sec < 10 ? '0' : '') + sec;
    }
    // Clamped at 0: a remux stream starting at 0 has a negative offset (the first frame is shown video-delay late).
    // The mode of the stream being played: a transient fallback transcodes ONE start (tmpMode) without changing the
    // mode chosen for the file (S.confirmed / S.step: saved, handed to the next episode, tried again at the next jump).
    function curMode() { return S.tmpMode || S.confirmed || S.step; }
    function realTime() { return Math.max(0, S.offset + (player.currentTime || 0)); }
    // A seek waiting for its debounce is where the viewer wants to be, not realTime().
    function playPos() { var p = seekCo.pending(); return p !== null ? p : realTime(); }
    // Read-only window for the recette (Playwright): what the player believes, without side effects.
    window.__sbPlayer = { state: function() { return {mode: curMode(), confirmed: S.confirmed, offset: S.offset, realTime: realTime(), audioIdx: S.audioIdx, burnSub: S.burnSub, remux: REMUX_ENABLED}; } };
    // Safari iOS : utiliser HLS au lieu de fMP4 (Safari coupe les streams fMP4 sans Range support)
    // Détection iPad Desktop Mode : platform peut être "MacIntel" ou futur "macOS" → /^Mac/
    var isIOS = (/iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream)
             || (/^Mac/.test(navigator.platform || '') && navigator.maxTouchPoints > 1 && !window.chrome);
    var isSafari = /Safari/.test(navigator.userAgent) && !/Chrome/.test(navigator.userAgent);
    // HLS uniquement pour Safari réel sur iOS (pas Chrome DevTools émulation mobile)
    // Chrome avec UA iPhone a toujours window.chrome défini ; sur vrai iOS tous les browsers sont WebKit
    var useHLS = isIOS && isSafari;
    function buildUrl(mode, audio, startSec) {
        if (mode === 'native') return base + '?' + pp + 'stream=1';
        // Sur Safari iOS, remplacer transcode par HLS
        var streamMode = (mode === 'transcode' && useHLS) ? 'hls' : mode;
        var url = base + '?' + pp + 'stream=' + streamMode + '&audio=' + (audio || 0);
        if (mode === 'transcode' || streamMode === 'hls') {
            url += '&quality=' + S.quality;
            if (S.filter && S.filter !== 'none') url += '&filter=' + S.filter;
            if (S.burnSub >= 0) url += '&burnSub=' + S.burnSub;
        }
        // Remux: the server finds the keyframe again from this value (idempotent), so keep the millisecond.
        if (startSec > 0) url += '&start=' + startSec.toFixed(mode === 'remux' ? 3 : 1);
        // Cache-bust pour éviter que le navigateur serve un ancien stream depuis le cache
        url += '&_t=' + Date.now();
        return url;
    }

    // ── Toast ─────────────────────────────────────────────────────────────────
    var toastSeen = {};
    function showToast(o) {
        if (o.once) {
            if (toastSeen[o.once]) return;
            toastSeen[o.once] = true;
        }
        var box = document.getElementById('toast-container');
        if (!box) {
            box = document.createElement('div');
            box.id = 'toast-container';
            document.body.appendChild(box);
        }
        var toast = document.createElement('div');
        toast.className = 'toast' + (o.type ? ' is-' + o.type : '');
        var body = document.createElement('div');
        body.className = 'toast-body';
        if (o.title) {
            var h = document.createElement('strong');
            h.className = 'toast-title';
            h.textContent = o.title;
            body.appendChild(h);
        }
        var txt = document.createElement('span');
        txt.textContent = o.message;
        body.appendChild(txt);
        if (o.action) {
            var a = document.createElement('a');
            a.className = 'toast-action';
            a.href = o.action.href;
            a.textContent = o.action.label;
            body.appendChild(a);
        }
        var close = document.createElement('button');
        close.className = 'toast-dismiss';
        close.setAttribute('aria-label', 'Fermer');
        close.textContent = '\u2715';
        toast.append(body, close);
        box.appendChild(toast);
        var remove = function() {
            if (!toast.isConnected) return;
            toast.classList.add('is-out');
            toast.addEventListener('animationend', function() { toast.remove(); }, {once: true});
        };
        close.addEventListener('click', remove);
        if (o.timeout !== 0) setTimeout(remove, o.timeout || 15000);
    }

    // ── Avertissement source 4K ───────────────────────────────────────────────
    // La hauteur injectée par PHP vient du cache ffprobe, vide pour un fichier
    // jamais lu : elle vaut 0 la première fois. La sonde asynchrone la corrige
    // plus bas — sans ça l'avertissement ne partirait jamais sur un fichier neuf.
    var uhdMinHeight = PLAYER_CONFIG.uhdMinHeight || 1440;
    var isUHDSource  = isVideo && (PLAYER_CONFIG.sourceHeight || 0) >= uhdMinHeight;

    function warnUHDTranscode() {
        if (!isUHDSource) return;
        showToast({
            once: 'uhd-transcode',
            type: 'warn',
            title: 'Source tr\u00E8s lourde \u2014 pr\u00E9f\u00E9rez le t\u00E9l\u00E9chargement',
            message: 'Le serveur r\u00E9encode la vid\u00E9o en ' + S.quality + 'p en direct : vous perdez la qualit\u00E9 d\u2019origine et le processeur tourne \u00E0 plein r\u00E9gime pour tout le monde. Le fichier t\u00E9l\u00E9charg\u00E9 est intact et ne co\u00FBte rien au serveur.',
            action: {href: PLAYER_CONFIG.dlUrl, label: 'T\u00E9l\u00E9charger l\u2019original'}
        });
    }

    // Confirme aupres du serveur qu'un autre 4K occupe le verrou avant de
    // l'annoncer : un errCode 4 seul ne dit pas pourquoi le flux a ete refuse.
    function checkUHDBusy() {
        var probeUrl = base + '?' + pp + 'stream=transcode&audio=' + (S.audioIdx || 0)
                     + '&quality=' + S.quality + '&slotcheck=1';
        fetch(probeUrl)
            .then(function(r) { return r.json(); })
            .then(function(d) {
                if (!d || !d.busy) return;
                plog('ERROR', 'refus verrou UHD');
                hint.textContent = 'Un autre flux haute r\u00E9solution est en cours.';
                hint.className = 'player-hint error';
                showToast({
                    once: 'uhd-busy',
                    type: 'error',
                    title: 'Un seul flux haute r\u00E9solution \u00E0 la fois',
                    message: 'Quelqu\u2019un regarde d\u00E9j\u00E0 une vid\u00E9o de ce type : le serveur ne peut pas en r\u00E9encoder deux en temps r\u00E9el. T\u00E9l\u00E9chargez le fichier, ou r\u00E9essayez plus tard.',
                    action: {href: PLAYER_CONFIG.dlUrl, label: 'T\u00E9l\u00E9charger l\u2019original'},
                    timeout: 0
                });
            })
            .catch(function() {});
    }

    // ── Position et config mémorisées ───────────────────────────────────────
    var posKey   = 'player_seek_' + base + pp;
    var cfgKey   = 'player_cfg_'  + base + pp;
    var rawPos = parseFloat(lsGet(posKey, '0'));
    var savedPos = isVideo && isFinite(rawPos) && rawPos >= 0 ? rawPos : 0;
    var savedCfg = (function() { try { return JSON.parse(lsGet(cfgKey, 'null')); } catch(e) { return null; } })();
    function saveCfg() {
        lsSet(cfgKey, JSON.stringify({
            mode: S.confirmed || '',
            audio: S.audioIdx,
            quality: S.quality,
            filter: S.filter,
            burnSub: S.burnSub
        }));
    }
    function clearCfg() { lsSet(cfgKey, 'null'); }
    // ── Navigation épisodes ─────────────────────────────────────────────────
    function transferCfgTo(targetPp) {
        lsSet('player_cfg_' + base + targetPp, JSON.stringify({
            mode: S.confirmed || '',
            audio: S.audioIdx,
            quality: S.quality,
            filter: S.filter,
            burnSub: S.burnSub
        }));
        // Ne PAS set player_seek_ — on ne veut pas de faux resume
        // Transférer la piste sous-titre sélectionnée
        var curSub = lsGet('player_sub_' + base + pp, '');
        if (curSub) lsSet('player_sub_' + base + targetPp, curSub);
    }
    function navigateEpisode(direction) {
        var ep = direction === 'next' ? episodeNav.next : episodeNav.prev;
        if (!ep) return;
        plog('NAV', direction + ' → ' + ep.name + ' | mode=' + curMode() + ' audio=' + S.audioIdx + ' quality=' + S.quality);
        transferCfgTo(ep.pp);
        window.location.href = ep.url;
    }
    var originalTitle = document.title;
    function updateTitle() {
        if (!isVideo || S.duration <= 0) return;
        var icon = player.paused ? '\u23F8' : '\u25B6';
        document.title = icon + ' ' + fmtTime(realTime()) + ' / ' + fmtTime(S.duration) + ' \u2014 ' + originalTitle;
    }

    // ── Plein écran ───────────────────────────────────────────────────────────
    function isFs() { return !!(document.fullscreenElement || document.webkitFullscreenElement || (isIOS && player.webkitDisplayingFullscreen)); }
    function isLandscapeMobile() { return window.innerHeight <= 500 && window.innerWidth > window.innerHeight; }
    function isImmersive() { return isFs() || isLandscapeMobile(); }
    function toggleFs() {
        if (isIOS && player.webkitEnterFullscreen) {
            if (player.webkitDisplayingFullscreen) player.webkitExitFullscreen();
            else player.webkitEnterFullscreen();
            return;
        }
        if (!isFs()) (playerCard.requestFullscreen || playerCard.webkitRequestFullscreen || function(){}).call(playerCard, {navigationUI: 'hide'});
        else (document.exitFullscreen || document.webkitExitFullscreen || function(){}).call(document);
    }
    var fsTitle = document.getElementById('fs-title');
    var autoHideDelay = ('ontouchstart' in window) ? 3000 : 2000; // snapshot at load — hybrid touch/mouse inherit touch delay
    function showFsControls() {
        playerCtrl.classList.remove('fs-hidden');
        if (fsTitle) fsTitle.classList.remove('fs-hidden');
        playerCard.classList.remove('hide-cursor');
        clearTimeout(S.fsHideTimer);
        if (isImmersive() && !player.paused) S.fsHideTimer = setTimeout(function() { playerCtrl.classList.add('fs-hidden'); if (fsTitle) fsTitle.classList.add('fs-hidden'); playerCard.classList.add('hide-cursor'); }, autoHideDelay);
    }
    function onFsChange() {
        if (fsBtn) { fsBtn.innerHTML = isFs() ? svgFsExit : svgFs; fsBtn.setAttribute('aria-pressed', isFs() ? 'true' : 'false'); }  // safe: static SVG constants
        if (isFs()) {
            player.style.height = ''; showFsControls();
            try { if (screen.orientation && screen.orientation.lock) screen.orientation.lock('landscape').catch(function(){}); } catch(e){}
        } else {
            clearTimeout(S.fsHideTimer); playerCtrl.classList.remove('fs-hidden'); playerCard.classList.remove('hide-cursor'); applyZoom();
            try { if (screen.orientation && screen.orientation.unlock) screen.orientation.unlock(); } catch(e){}
        }
    }
    document.addEventListener('fullscreenchange',        onFsChange);
    document.addEventListener('webkitfullscreenchange',  onFsChange);
    player.addEventListener('webkitbeginfullscreen',     onFsChange);
    player.addEventListener('webkitendfullscreen',       onFsChange);
    playerCard.addEventListener('mousemove',  function() { if (isImmersive()) showFsControls(); });
    playerCard.addEventListener('click',      function() { if (isImmersive()) showFsControls(); });
    playerCard.addEventListener('touchstart', function() { if (isImmersive()) showFsControls(); }, {passive:true});
    player.addEventListener('pause', function() { clearTimeout(S.fsHideTimer); playerCtrl.classList.remove('fs-hidden'); if (fsTitle) fsTitle.classList.remove('fs-hidden'); playerCard.classList.remove('hide-cursor'); });

    // Paysage mobile : auto-hide controles comme en fullscreen
    window.addEventListener('resize', function() {
        if (isLandscapeMobile() && !player.paused) showFsControls();
        if (!isLandscapeMobile() && !isFs()) { clearTimeout(S.fsHideTimer); playerCtrl.classList.remove('fs-hidden'); if (fsTitle) fsTitle.classList.remove('fs-hidden'); playerCard.classList.remove('hide-cursor'); }
    }, _sig);

    // ── Zoom ─────────────────────────────────────────────────────────────────
    function applyZoom() {
        player.style.objectFit = zoomModes[zoomIndex];
        // En mode windowed, fixer la hauteur pour que cover/fill aient un effet
        if (!isFs()) {
            if (zoomIndex === 0) { player.style.height = ''; }
            else if (player.videoWidth > 0) { player.style.height = player.offsetHeight + 'px'; }
        }
    }
    function toggleZoom() {
        zoomIndex = (zoomIndex + 1) % zoomModes.length;
        // En windowed, relâcher la hauteur avant de la re-fixer pour recalculer
        if (!isFs() && zoomIndex === 0) player.style.height = '';
        applyZoom();
        lsSet('asc_zoom', zoomModes[zoomIndex]);
        osd.textContent = '\uD83D\uDD0D Zoom: ' + zoomLabels[zoomIndex];
        osd.classList.add('visible');
        clearTimeout(osdTimer);
        osdTimer = setTimeout(function() { osd.classList.remove('visible'); }, 1200);
    }
    (function initZoom() {
        var saved = lsGet('asc_zoom', 'contain');
        var idx = zoomModes.indexOf(saved);
        if (idx !== -1) zoomIndex = idx;
        // Appliquer après le chargement de la vidéo pour avoir les dimensions
        if (idx > 0) {
            player.addEventListener('loadedmetadata', function onMeta() {
                player.removeEventListener('loadedmetadata', onMeta);
                applyZoom();
            });
        }
        player.style.objectFit = zoomModes[zoomIndex];
    })();

    // ── Stream ────────────────────────────────────────────────────────────────
    function lockSize()   { if (isVideo && player.videoWidth > 0) player.style.minHeight = player.offsetHeight + 'px'; }
    function unlockSize() { player.style.minHeight = ''; }

    // Remux is possible here: switched on (server mode + sb_remux) and the probe says the file can be copied.
    function remuxPossible(d) {
        return REMUX_ENABLED && PlayerSeek.remuxEligible(d, {maxKbps: REMUX_MAX_KBPS, burnSub: S.burnSub, filter: S.filter, audioIdx: S.audioIdx, hls: useHLS});
    }
    // The viewer asks for the remux (quality menu or mode button): no burnt subtitle, no filter, nothing sticky.
    // A track the remux cannot carry (codec, bitrate) keeps the transcode and says so.
    function chooseRemux() {
        var pos = playPos();
        S.preBurnMode = ''; S.pageSticky = false; S.tmpMode = ''; S.stallCount = 0;
        if (S.burnSub >= 0) { S.burnSub = -1; Subs.cues = []; if (Subs._div) Subs._div.textContent = ''; }
        if (S.filter !== 'none') { S.filter = 'none'; var fSel = trackBar.querySelector('select[data-track="filter"]'); if (fSel) fSel.value = 'none'; }
        if (!(probeData && remuxPossible(probeData))) {
            var why = probeData ? PlayerSeek.remuxRefusal(probeData, {maxKbps: REMUX_MAX_KBPS, burnSub: S.burnSub, filter: S.filter, audioIdx: S.audioIdx, hls: useHLS}) : '';
            var msg = 'Remux impossible' + (why ? ' : ' + why : ' pour cette piste');
            hint.textContent = msg; hint.className = 'player-hint';
            clearTimeout(S.remuxHintTimer);
            S.remuxHintTimer = setTimeout(function() { if (hint.textContent === msg) hint.textContent = ''; }, 5000);
            syncQualitySelect(); return;
        }
        S.step = S.confirmed = 'remux';
        hint.textContent = ''; updateModeUI(); saveCfg(); startStream(pos);
    }
    function syncQualitySelect() {
        var qSel = trackBar && trackBar.querySelector('select[data-track="quality"]');
        if (!qSel) return;
        var hasR = !!qSel.querySelector('option[value="remux"]');
        qSel.value = (curMode() === 'remux' && hasR) ? 'remux' : String(S.quality);
    }
    // Last step of every start: point the <video> at the stream.
    function loadSource(mode, urlStart, forcePaused) {
        S.hasFailed = false;
        var keepPaused = forcePaused || (S.remuxWait && S.waitUserPaused); // the viewer paused while the keyframe was asked
        S.remuxWait = false; S.waitPlayed = false; S.waitUserPaused = false;
        S.lastStartAt = Date.now(); // the stream request starts here, not when the keyframe was asked
        
        clearTimeout(S.videoWidthTimer);
        Subs.resetIdx();
        lockSize();
        updateModeUI();
        player.src = isVideo ? buildUrl(mode, S.audioIdx, urlStart) : base + '?' + pp + 'stream=1';
        player.load();
        player.playbackRate = S.speed;
        if (!keepPaused) player.play().catch(function(e) { if (e && e.name === 'NotAllowedError') hint.textContent = 'Appuyer sur ▶ pour lire'; });
    }
    // The remux could not start where asked (start unknown, probe slot busy, network): transcode instead, same position.
    // Slow line (stalls) or a stream that cannot be decoded = lasting: the transcode becomes the mode of the file.
    // A busy probe slot, an unknown keyframe, a network incident or a refused start are not: that start alone is
    // transcoded and the next jump tries the remux again. A second one in a row (no remux played in between) sticks
    // for this page only (tmpMode stays until the reload): nothing is saved, nothing is handed to the next episode.
    function transientFall() { if (S.transientFalls >= 1) S.pageSticky = true; else S.transientFalls++; }
    function remuxToTranscode(pos, why) {
        var lasting = why === 'stalls' || why === 'stall_watchdog';
        var keepPaused = S.remuxWait && S.waitUserPaused; // the viewer paused while the keyframe was asked
        plog('STREAM', 'remux → transcode (' + why + (lasting ? '' : ', not kept') + ') at ' + pos.toFixed(1));
        S.remuxWait = false; S.stallCount = 0; S.remuxStalls = []; // the transcode has its own, longer stall timeouts
        if (lasting) S.step = S.confirmed = 'transcode'; else transientFall();
        sendTelemetry('mode_cascade', {mode: 'transcode', extra: {from: 'remux', reason: why, lasting: lasting}});
        hint.textContent = 'Transcodage en cours...'; hint.className = 'player-hint transcoding';
        S.tmpMode = lasting ? '' : 'transcode';
        updateModeUI();
        startStream(pos, {tmp: !lasting, keepPaused: keepPaused});
    }
    // Remux start: the video is copied, so the stream begins on a keyframe. The server says which one (and the content
    // time at stream time 0) BEFORE the stream is requested; the stream is then asked for exactly that keyframe.
    function startRemux(t, forwardFrom, gen) {
        if (t <= 0) {
            // Content time at stream time 0: first keyframe minus the video delay (probe), -delay when the keyframe is at 0.
            S.offset = probeData && typeof probeData.videoOffset0 === 'number' ? probeData.videoOffset0 : -(probeData && typeof probeData.videoDelay === 'number' ? probeData.videoDelay : 0);
            loadSource('remux', 0);
            return;
        }
        // Provisional, only until the answer: the old stream is paused and keeps its currentTime, so the offset makes
        // realTime() read t (bar, counter, resume position, a +10 pressed meanwhile).
        S.offset = PlayerSeek.waitOffset(t, player.currentTime);
        S.remuxWait = true; S.waitPlayed = false; S.waitUserPaused = false;
        try { player.pause(); } catch (e) {}
        var ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
        S.keyframeAbort = ctrl;
        var timer = setTimeout(function() { if (ctrl) ctrl.abort(); }, 4000);
        var failed = false;
        function fail(why) {
            if (failed) return; failed = true; clearTimeout(timer);
            // A +10 pressed during the wait (its target is on the bar) is where the viewer wants to be.
            var wanted = seekCo.pending();
            if (gen === S.startGen) remuxToTranscode(wanted !== null ? wanted : t, why);
        }
        fetch(base + '?' + pp + 'keyframe=' + t.toFixed(3) + '&mode=remux', ctrl ? {signal: ctrl.signal, credentials: 'same-origin'} : {credentials: 'same-origin'})
            .then(function(r) { return r.json(); })
            .then(function(d) {
                if (failed) return;
                clearTimeout(timer);
                if (gen !== S.startGen) return; // a newer start took over
                var pick = d && d.ok ? PlayerSeek.pickKeyframe(d, forwardFrom) : null;
                if (!pick) { fail('keyframe_unknown'); return; }
                S.offset = pick.offset;
                Subs._syncTrack(); // iOS <track> cues follow S.offset
                plog('STREAM', 'remux start t=' + t.toFixed(2) + ' → keyframe ' + pick.start.toFixed(3) + ' (' + pick.which + ') offset=' + pick.offset.toFixed(3));
                loadSource('remux', pick.start);
            })
            .catch(function() { fail('keyframe_error'); });
    }
    function startStream(resumeAt, opts) {
        opts = opts || {};
        S.dlStop = null;
        seekCo.cancel(); S.seekPending = false;
        clearTimeout(S.failRetryTimer);
        var gen = ++S.startGen;
        S.tmpMode = (opts.tmp || (S.pageSticky && (S.confirmed || S.step) === 'remux')) ? 'transcode' : ''; // sticky only replaces a remux
        S.remuxWait = false; S.seekFrom = null; // startRemux raises the wait again; the chain of jumps ends with this start
        if (S.keyframeAbort) { try { S.keyframeAbort.abort(); } catch (e) {} S.keyframeAbort = null; }
        var mode = curMode();
        if (mode === 'transcode') warnUHDTranscode();
        plog('STREAM', 'startStream mode=' + mode + ' resumeAt=' + (resumeAt || 0).toFixed(1) + ' audio=' + S.audioIdx + ' quality=' + S.quality + ' burnSub=' + S.burnSub);
        sendTelemetry('start', {mode: mode, extra: {quality: S.quality, audio: S.audioIdx, burnSub: S.burnSub, resume: Math.round(resumeAt||0)}});
        firstPlayingEmitted = false;
        clearStallWatchdog();
        watchMarked = false;
        // En mode natif, le navigateur gère le seek via player.currentTime (pas de &start= dans l'URL)
        if (mode === 'native' && resumeAt > 0) {
            plog('STREAM', 'native seek via currentTime → ' + resumeAt.toFixed(1));
            S.offset = 0;
            S.hasFailed = false;
            clearTimeout(S.videoWidthTimer);
            Subs.resetIdx();
            lockSize();
            updateModeUI();
            player.src = isVideo ? buildUrl(mode, S.audioIdx, 0) : base + '?' + pp + 'stream=1';
            player.load();
            player.playbackRate = S.speed;
            var seekTarget = resumeAt;
            if (player.readyState >= 1) {
                player.currentTime = seekTarget;
            } else {
                player.addEventListener('loadedmetadata', function onMeta() {
                    player.removeEventListener('loadedmetadata', onMeta);
                    player.currentTime = seekTarget;
                });
            }
            player.play().catch(function(e) { if (e && e.name === 'NotAllowedError') hint.textContent = 'Appuyer sur ▶ pour lire'; });
            return;
        }
        if (mode === 'remux' && isVideo) { startRemux(resumeAt || 0, opts.forwardFrom, gen); return; }
        // Transcode / HLS: the server decodes up to the exact frame, the stream begins at resumeAt.
        S.offset = resumeAt || 0;
        loadSource(mode, S.offset, opts.keepPaused);
    }

    // A click on Télécharger: the viewer wants the file, not the stream. Everything the page made the server run stops
    // (stream, background subtitle extraction); ▶ starts again at the same position.
    function stopForDownload() {
        var pos = player.ended ? 0 : playPos();
        seekCo.cancel(); S.seekPending = false;
        clearTimeout(S.failRetryTimer); clearTimeout(S.videoWidthTimer);
        clearInterval(S.autoNextTimer); S.autoNextTimer = null;
        if (S.keyframeAbort) { try { S.keyframeAbort.abort(); } catch (e) {} S.keyframeAbort = null; }
        ++S.startGen; ++Subs._gen; // a keyframe or subtitle answer still on its way starts nothing
        S.remuxWait = false; S.hasFailed = false;
        player.pause();
        clearStallWatchdog();
        player.removeAttribute('src');
        player.load();
        S.offset = pos; S.dlStop = pos; // currentTime is 0 without a source: realTime() still reads pos
        player.dispatchEvent(new Event('pause')); // load() dropped the queued one: the buttons would still show a playing video
        hint.textContent = 'Lecture arrêtée pour le téléchargement. Appuyer sur ▶ pour lire'; hint.className = 'player-hint';
        plog('STREAM', 'stopped for the download at ' + pos.toFixed(1));
        if (isVideo) fetch(base + '?' + pp + 'precache_stop=1', {credentials: 'same-origin', keepalive: true}).catch(function() {});
    }
    // A start nobody clicked for (page opening, late probe): not after a click on Télécharger.
    function autoStart(pos) {
        if (S.dlStop !== null) { S.offset = S.dlStop = pos; return; }
        startStream(pos);
    }
    var dlBtn = document.getElementById('dl-btn');
    if (dlBtn) dlBtn.addEventListener('click', stopForDownload);

    // Choisit le mode optimal à partir du probe (avant de démarrer le stream)
    var _canPlayEl = document.createElement('video');
    function canPlay(mime) { var t = _canPlayEl.canPlayType(mime); return t === 'probably' || t === 'maybe'; }

    function chooseModeFromProbe(d) {
        var _r = _chooseModeFromProbe(d);
        plog('PROBE', 'chooseModeFromProbe → ' + _r + ' (codec=' + (d && d.videoCodec || '?') + ' isMP4=' + (d && d.isMP4) + ' isMKV=' + (d && d.isMKV) + ')');
        return _r;
    }
    // Teste si le navigateur supporte un codec audio nativement via canPlayType
    var _audioMimeMap = {
        'aac': 'mp4a.40.2', 'mp3': 'mp3', 'opus': 'opus', 'vorbis': 'vorbis',
        'ac3': 'ac-3', 'eac3': 'ec-3', 'flac': 'flac',
        'dts': 'dts+', 'truehd': 'mlpa'
    };
    function canPlayAudio(codec) {
        var c = (codec || '').toLowerCase();
        var mime = _audioMimeMap[c];
        if (!mime) return false;
        return canPlay('audio/mp4; codecs="' + mime + '"') || canPlay('video/mp4; codecs="' + mime + '"');
    }

    function _chooseModeFromProbe(d) {
        if (!d || !d.videoCodec) return 'native';
        var c  = d.videoCodec.toLowerCase();
        // Teste la piste audio sélectionnée (S.audioIdx), fallback sur la première
        var audioArr = d.audio || [];
        var selectedAudio = audioArr[S.audioIdx] || audioArr[0] || null;
        var nativeAudio = selectedAudio ? canPlayAudio(selectedAudio.codec) : true;
        if (c === 'h264') {
            if (d.isMP4 && nativeAudio) return 'native';
            if (d.isMKV && nativeAudio && canPlay('video/x-matroska; codecs="avc1"')) return 'native';
            return remuxPossible(d) ? 'remux' : 'transcode';
        }
        if (c === 'vp9' || c === 'vp8') {
            if (nativeAudio && d.isMKV && canPlay('video/webm; codecs="vp9"')) return 'native';
            if (nativeAudio && canPlay('video/webm; codecs="' + (c === 'vp9' ? 'vp09' : 'vp8') + '"')) return 'native';
            return 'transcode';
        }
        if (c === 'av1' || c === 'av01') {
            if (nativeAudio && (canPlay('video/webm; codecs="av01.0.05M.08"') || canPlay('video/mp4; codecs="av01"'))) return 'native';
            return 'transcode';
        }
        // HEVC : natif si le navigateur supporte HEVC ET audio compatible
        if (c === 'hevc') {
            var hevcSupported = canPlay('video/mp4; codecs="hvc1"') || canPlay('video/mp4; codecs="hev1"')
                || canPlay('video/webm; codecs="hvc1"') || canPlay('video/x-matroska; codecs="hvc1"');
            if (hevcSupported && nativeAudio && (d.isMP4 || d.isMKV)) return 'native';
            return 'transcode';
        }
        return 'transcode';
    }

    // MediaError codes : 1=ABORTED, 2=NETWORK, 3=DECODE, 4=SRC_NOT_SUPPORTED.
    // Messages catégorisés pour aider l'user à comprendre pourquoi ça plante.
    function errorMessage(errCode, mode) {
        if (errCode === 1) return 'Lecture interrompue.';
        if (errCode === 2) return 'Erreur réseau persistante. Vérifiez votre connexion.';
        if (errCode === 3 && mode === 'transcode') return 'Erreur de transcodage serveur — recharger la page peut aider.';
        if (errCode === 3) return 'Format vidéo corrompu ou non décodable.';
        if (errCode === 4 && mode === 'native') return 'Codec non supporté par votre navigateur, essai du transcodage...';
        if (errCode === 4) return 'Source vidéo invalide ou serveur inaccessible.';
        return 'Lecture impossible. Utilisez le bouton Télécharger.';
    }
    function onFail() {
        if (S.hasFailed || S.dlStop !== null) return;
        S.hasFailed = true;
        var pos = playPos();
        var errCode = player.error ? player.error.code : 0;
        plog('ERROR', 'onFail step=' + S.step + ' confirmed=' + S.confirmed + ' errCode=' + errCode + ' pos=' + pos.toFixed(1));
        sendTelemetry('fail', {mode: curMode(), error_code: errCode, extra: {pos: Math.round(pos), step: S.step, retries: S.failRetries}});
        // Erreur réseau (code 2) : retry simple sans cascader le mode
        if (errCode === 2 && S.failRetries < 3) {
            S.failRetries++;
            S.hasFailed = false;
            plog('ERROR', 'network error → retry #' + S.failRetries);
            hint.textContent = 'Erreur r\u00E9seau, retry #' + S.failRetries + '...'; hint.className = 'player-hint';
            S.failRetryTimer = setTimeout(function() {
                // Ne pas retry si l'onglet est caché (évite les ffmpeg orphelins)
                if (document.hidden) { plog('ERROR', 'tab hidden, deferring retry'); S.hasFailed = true; return; }
                startStream(pos);
            }, 1500);
            return;
        }
        // Erreur réseau épuisée : erreur définitive (pas de cascade)
        if (errCode === 2) {
            hint.textContent = errorMessage(errCode, curMode());
            hint.className = 'player-hint error';
            return;
        }
        // Un refus du verrou UHD remonte en errCode 4 : lever le doute avant d'afficher
        if (errCode === 4 && isUHDSource && curMode() === 'transcode') {
            checkUHDBusy();
        }
        // Cascade : native/remux → transcode → erreur définitive
        if (S.confirmed !== 'transcode' && !S.tmpMode && (S.step === 'native' || S.step === 'remux')) {
            var fromMode = S.step;
            // A refused remux start (503 reaches the <video> as error 4) may be a busy server: this start only, once.
            var thisStartOnly = fromMode === 'remux' && errCode === 4;
            // Native that fails: the remux next when it can carry the file (native, then remux, then transcode).
            if (fromMode === 'native' && probeData && remuxPossible(probeData)) {
                S.step = 'remux'; S.confirmed = '';
                plog('ERROR', 'cascade → remux');
                sendTelemetry('mode_cascade', {mode: 'remux', extra: {from: fromMode, error_code: errCode, lasting: false}});
                hint.textContent = 'Remux en cours...'; hint.className = 'player-hint';
                updateModeUI();
                startStream(pos);
                return;
            }
            if (thisStartOnly) { transientFall(); S.tmpMode = 'transcode'; } else S.step = S.confirmed = 'transcode';
            plog('ERROR', 'cascade → transcode' + (thisStartOnly ? ' (this start only)' : ''));
            sendTelemetry('mode_cascade', {mode: 'transcode', extra: {from: fromMode, error_code: errCode, lasting: !thisStartOnly}});
            hint.textContent = 'Transcodage en cours...'; hint.className = 'player-hint transcoding';
            updateModeUI();
            startStream(pos, {tmp: thisStartOnly});
        } else {
            hint.textContent = errorMessage(errCode, curMode());
            hint.className = 'player-hint error';
        }
    }
    player.addEventListener('error', onFail);

    // Note: le listener 'playing' principal est défini après le stall watchdog (voir plus bas)

    // ── Stall watchdog ────────────────────────────────────────────────────────
    // Timeout différencié : transcode HEVC/burnSub est lent à démarrer (décodage
    // depuis le keyframe précédent + filtre overlay). Un timeout trop court crée
    // une boucle de retries qui spawne plusieurs ffmpeg en parallèle.
    // remux  : 10s  (quasi zéro délai, copie vidéo)
    // transcode sans burnSub : 20s  (décode depuis keyframe)
    // transcode avec burnSub : 30s  (décode + overlay = très lourd sur 4K HEVC)
    function stallTimeout() {
        var base = curMode() === 'remux' ? 10000 : (useHLS ? 30000 : (S.burnSub >= 0 ? 30000 : 20000));
        return Math.min(base * Math.pow(2, Math.min(S.stallCount, 6)), 120000); // exponentiel, cap 2min
    }
    function startStallWatchdog() {
        clearStallWatchdog();
        if (!isVideo || S.confirmed === 'native') return;
        var elapsed = 0;
        S.stallInterval = setInterval(function() {
            if (!player.paused && player.readyState < 3) { var m = curMode() !== 'native' ? "File d'attente... " : 'Chargement... '; hint.textContent = m + (++elapsed) + 's'; hint.className = 'player-hint'; }
        }, 1000);
        S.stallTimer = setTimeout(function() {
            clearStallWatchdog();
            if (player.readyState < 3 && !player.paused) {
                S.stallCount++;
                if (curMode() === 'remux' && S.stallCount >= 3) { remuxToTranscode(playPos(), 'stall_watchdog'); return; }
                plog('STALL', 'watchdog retry #' + S.stallCount + ' timeout=' + stallTimeout() + 'ms readyState=' + player.readyState);
                sendTelemetry('stall', {mode: curMode(), elapsed_ms: stallTimeout(), extra: {retry: S.stallCount, readyState: player.readyState}});
                hint.textContent = 'Retry #' + S.stallCount + '...'; hint.className = 'player-hint';
                startStream(playPos());
            }
        }, stallTimeout());
    }
    function clearStallWatchdog() {
        clearTimeout(S.stallTimer); clearInterval(S.stallInterval);
        S.stallTimer = S.stallInterval = null;
    }
    // Reset stallCount après 30s de lecture stable (évite les délais de 2min après une reprise réseau)
    var stableTimer = null;
    // CHAPTER_MARKERS must be set synchronously before the page script runs; runtime
    // assignment after loadedmetadata fires won't take effect until next video load.
    function renderChapterMarkers() {
        var chapters = window.CHAPTER_MARKERS;
        seekBar.querySelectorAll('.seek-marker').forEach(function(m) { m.remove(); });
        var dur = S.duration > 0 ? S.duration : (player.duration && isFinite(player.duration) ? player.duration : 0);
        if (!chapters || !chapters.length || !dur) return;
        chapters.forEach(function(ch) {
            if (typeof ch.time !== 'number' || ch.time <= 0 || ch.time >= dur) return;
            var mark = document.createElement('span');
            mark.className = 'seek-marker';
            mark.style.left = (ch.time / dur * 100) + '%';
            if (ch.title) mark.title = ch.title;
            seekBar.appendChild(mark);
        });
    }

    player.addEventListener('loadedmetadata', function() {
        if (S.duration <= 0 && player.duration && isFinite(player.duration)) {
            S.duration = player.duration;
            timeTotal.textContent = fmtTime(S.duration);
            seekBar.style.display = 'flex';
        }
        renderChapterMarkers();
    });

    player.addEventListener('waiting', function() {
        plog('EVENT', 'waiting | stallCount=' + S.stallCount + ' ct=' + (player.currentTime||0).toFixed(1)); clearTimeout(stableTimer); stableTimer = null;
        // Remux sends the source bitrate: three underruns in 60 s (not counting the start) = the line cannot follow.
        if (curMode() === 'remux' && !S.seekPending && Date.now() - S.lastStartAt > 3000) {
            S.remuxStalls.push(Date.now());
            if (PlayerSeek.remuxShouldFallback(S.remuxStalls, Date.now())) { S.remuxStalls = []; remuxToTranscode(playPos(), 'stalls'); return; }
        }
        startStallWatchdog();
    });
    player.addEventListener('playing', function() {
        plog('EVENT', 'playing | mode=' + curMode() + ' offset=' + S.offset.toFixed(1) + ' ct=' + (player.currentTime || 0).toFixed(1) + ' realTime=' + realTime().toFixed(1));
        if (!firstPlayingEmitted) {
            firstPlayingEmitted = true;
            sendTelemetry('playing', {mode: curMode(), elapsed_ms: Date.now() - sessionStartedAt, extra: {pos: Math.round(realTime())}});
        }
        unlockSize();
        Subs.resetIdx();
        clearStallWatchdog();
        clearTimeout(S.videoWidthTimer);
        S.failRetries = 0;
        clearTimeout(stableTimer);
        stableTimer = setTimeout(function() { S.stallCount = 0; }, 30000);
        var mode = curMode();
        if (mode === 'remux' && !S.remuxWait) S.transientFalls = 0; // a remux played (not the old stream resumed during a keyframe wait)
        if ((mode === 'native' || mode === 'remux') && isVideo && !S.confirmed) {
            S.videoWidthTimer = setTimeout(function() {
                if (S.remuxWait) return; // the old stream, resumed while a keyframe is asked: not the one to confirm
                if (player.videoWidth === 0) onFail();
                else { S.confirmed = mode; hint.textContent = ''; updateModeUI(); }
            }, mode === 'native' ? 4000 : 3000);
            return;
        }
        hint.textContent = '';
    });
    player.addEventListener('pause', function() { clearStallWatchdog(); clearTimeout(stableTimer); stableTimer = null; if (S.remuxWait && S.waitPlayed) S.waitUserPaused = true; });
    player.addEventListener('play', function() { if (S.remuxWait) S.waitPlayed = true; });
    // Every way to play (button, tap, keyboard, headset) ends in play(), which fires this even without a source.
    // After the listener above: the pause() of the remux start this one triggers must not read as the viewer pausing.
    player.addEventListener('play', function() {
        if (S.dlStop === null) return;
        hint.textContent = '';
        startStream(S.dlStop);
        if (Subs._pending >= 0) Subs.load(Subs._pending);
    });

    // ── Module sous-titres ────────────────────────────────────────────────────
    var SUBS_BUSY_BUDGET_MS = 40 * 60 * 1000; // as long as the longest pre-cache (huge files)
    var Subs = {
        cues: [], types: [], urls: [],
        _div: null, _divTop: null, _idx: 0, _gen: 0, _track: null, _trackUrl: null,
        _pending: -1, // text track asked and not loaded yet
        resetIdx: function() { this._idx = this.cues.length ? this._find(realTime()) : 0; },
        _find: function(t) {
            var lo = 0, hi = this.cues.length;
            while (lo < hi) { var mid = (lo + hi) >> 1; if (this.cues[mid].end <= t) lo = mid + 1; else hi = mid; }
            return lo;
        },
        // <track> pour sous-titres en fullscreen natif iOS (DOM overlay invisible derrière le player natif)
        _syncTrack: function() {
            if (!isIOS) return;
            if (this._track) { this._track.remove(); this._track = null; }
            if (this._trackUrl) { URL.revokeObjectURL(this._trackUrl); this._trackUrl = null; }
            if (!this.cues.length) return;
            var lines = ['WEBVTT', ''];
            for (var i = 0; i < this.cues.length; i++) {
                var c = this.cues[i];
                var st = c.start - S.offset, en = c.end - S.offset;
                if (en <= 0) continue;
                if (st < 0) st = 0;
                // Préserve la position pour iOS native track : line:10% = top, default bottom
                var lineSetting = c.pos === 'top' ? ' line:10%' : '';
                lines.push(this._fmtVtt(st) + ' --> ' + this._fmtVtt(en) + lineSetting);
                lines.push(c.text);
                lines.push('');
            }
            var blob = new Blob([lines.join('\n')], {type: 'text/vtt'});
            this._trackUrl = URL.createObjectURL(blob);
            this._track = document.createElement('track');
            this._track.kind = 'subtitles';
            this._track.label = 'Sous-titres';
            this._track.srclang = 'und';
            this._track.src = this._trackUrl;
            player.appendChild(this._track);
            this._track.track.mode = player.webkitDisplayingFullscreen ? 'showing' : 'hidden';
        },
        _fmtVtt: function(s) {
            var h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), sec = s % 60;
            return (h < 10 ? '0' : '') + h + ':' + (m < 10 ? '0' : '') + m + ':' + (sec < 10 ? '0' : '') + sec.toFixed(3);
        },
        _lastTxt: '', _lastTopTxt: '',
        // Convertit un texte de cue en span HTML safe (sanitize tags + escape entities)
        _renderCueHtml: function(txt) {
            if (!txt) return '';
            // \x00 and \x01 stand for '<' and '>' of allowed tags below: a cue must not bring its own.
            var safe = txt.replace(/[\x00\x01]/g, '')
                          .replace(/<(\/?(b|i|u|em|strong|s))\s*>/gi, '\x00$1\x01')
                          .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
                          .replace(/\x00/g,'<').replace(/\x01/g,'>');
            return '<span style="background:rgba(0,0,0,.78);color:#fff;padding:.2em .6em;border-radius:4px;line-height:1.4;display:inline-block;max-width:100%;word-break:break-word;white-space:pre-line">' + safe + '</span>';
        },
        render: function() {
            if (!this._div) return;
            var t = realTime(), bottomTxt = '', topTxt = '';
            if (this.cues.length) {
                while (this._idx < this.cues.length && this.cues[this._idx].end <= t) this._idx++;
                // Cherche tous les cues actifs à t (peut y en avoir plusieurs : sign au top + dialogue au bottom)
                for (var i = this._idx; i < this.cues.length; i++) {
                    var c = this.cues[i];
                    if (c.start > t) break;
                    if (c.end <= t) continue;
                    if (c.pos === 'top') topTxt = topTxt ? topTxt + '\n' + c.text : c.text;
                    else                 bottomTxt = bottomTxt ? bottomTxt + '\n' + c.text : c.text;
                }
            }
            if (bottomTxt !== this._lastTxt) {
                this._lastTxt = bottomTxt;
                this._div.innerHTML = this._renderCueHtml(bottomTxt);
            }
            if (this._divTop && topTxt !== this._lastTopTxt) {
                this._lastTopTxt = topTxt;
                this._divTop.innerHTML = this._renderCueHtml(topTxt);
            }
        },
        // The saved or default track, chosen by the page: waits for ▶ after a click on Télécharger.
        autoLoad: function(idx) {
            if (S.dlStop !== null) { this._pending = idx; return; }
            this.load(idx);
        },
        // isRetry: called by our own timer (same track): the counters go on; a user's choice starts them again.
        load: function(idx, isRetry) {
            if (!isRetry) { this._emptyRetries = 0; this._busyStart = Date.now(); }
            if (/^Chargement des sous-titres/.test(hint.textContent)) hint.textContent = '';
            plog('SUBS', 'load idx=' + idx + ' type=' + (this.types[idx]||'off') + ' wasBurning=' + (S.burnSub >= 0));
            var gen = ++this._gen;
            var wasBurning = S.burnSub >= 0, pos = playPos();
            this.cues = []; this._idx = 0; S.burnSub = -1;
            this._pending = idx >= 0 && this.types[idx] !== 'image' && this.urls[idx] ? idx : -1;
            if (this._div) this._div.innerHTML = '';
            this._syncTrack();
            // Burning a picture subtitle forces the transcode: remember a remux to bring it back when the burn ends.
            if (idx >= 0 && this.types[idx] === 'image' && !wasBurning) S.preBurnMode = S.confirmed || S.step; // the mode of the file, not of a passing transcode
            if (wasBurning && !(idx >= 0 && this.types[idx] === 'image')) {
                if (S.preBurnMode === 'remux' && probeData && remuxPossible(probeData)) S.step = S.confirmed = 'remux';
                S.preBurnMode = '';
            }
            if (idx >= 0 && this.types[idx] === 'image') {
                S.burnSub = idx; S.confirmed = S.step = 'transcode';
                hint.textContent = 'Transcodage avec sous-titres...'; hint.className = 'player-hint transcoding';
                saveCfg(); startStream(pos);
            } else if (idx >= 0 && this.urls[idx]) {
                if (wasBurning) startStream(pos);
                var self = this;
                // Le pré-cache background (lancé au probe) a probablement déjà rempli le cache
                // Si pas encore prêt, le serveur fait l'extraction complète (~30-50s sur gros fichiers)
                var giveUp = function() {
                    self._pending = -1;
                    hint.textContent = 'Sous-titres indisponibles'; hint.className = 'player-hint error';
                    setTimeout(function() { if (hint.textContent === 'Sous-titres indisponibles') hint.textContent = ''; }, 4000);
                };
                if (!isRetry) { hint.textContent = 'Chargement des sous-titres\u2026'; hint.className = 'player-hint'; }
                fetch(this.urls[idx], {credentials:'same-origin'})
                    .then(function(r) {
                        // 503 + Retry-After: the server is still reading the file for all the tracks (pre-cache): ask again
                        if (r.status === 503) {
                            var ra = parseInt(r.headers && r.headers.get ? r.headers.get('Retry-After') : '', 10);
                            return {busy: true, wait: (ra > 0 ? Math.min(ra, 60) : 4) * 1000};
                        }
                        if (!r.ok) return {failed: true};
                        return r.text();
                    })
                    .then(function(t) {
                        if (gen !== self._gen) { plog('SUBS', 'DISCARDED: gen=' + gen + ' current=' + self._gen); return; }
                        if (t && t.failed) { giveUp(); return; }
                        if (t && t.busy) {
                            // A time budget (the longest pre-cache of a huge file lasts 40 min), not a count of tries
                            // Real time since the user's choice (each request is held by the server for a few seconds too)
                            var waited = Date.now() - (self._busyStart || Date.now());
                            if (waited + t.wait > SUBS_BUSY_BUDGET_MS) { giveUp(); return; }
                            // Never hide another message (a final playback error) behind the waiting one
                            if (!hint.textContent || /^Chargement des sous-titres/.test(hint.textContent)) {
                                hint.textContent = waited > 30000 ? 'Chargement des sous-titres\u2026 (long sur un gros fichier)' : 'Chargement des sous-titres\u2026';
                                hint.className = 'player-hint';
                            }
                            setTimeout(function() { if (gen === self._gen) self.load(idx, true); }, t.wait);
                            return;
                        }
                        if (!t || !t.trim()) {
                            self._emptyRetries = (self._emptyRetries || 0) + 1;
                            plog('SUBS', 'empty VTT response #' + self._emptyRetries + ' — server may still be extracting');
                            if (self._emptyRetries >= 5) { giveUp(); return; }
                            hint.textContent = 'Extraction des sous-titres... (' + self._emptyRetries + '/5)'; hint.className = 'player-hint';
                            setTimeout(function() { if (gen === self._gen) self.load(idx, true); }, 5000);
                            return;
                        }
                        self._emptyRetries = 0; self._pending = -1;
                        if (/^Chargement des sous-titres/.test(hint.textContent)) hint.textContent = '';
                        self.cues = parseVTT(t);
                        self._idx = self._find(realTime());
                        self._syncTrack();
                        plog('SUBS', 'loaded ' + self.cues.length + ' cues, idx=' + self._idx + ' time=' + realTime().toFixed(1));
                    })
                    .catch(function(e) { plog('SUBS', 'fetch error: ' + e); });
            } else {
                if (wasBurning) startStream(pos);
                if (idx >= 0 && this.types[idx] === 'unknown') {
                    hint.textContent = 'Sous-titres non pris en charge'; hint.className = 'player-hint error';
                    setTimeout(function() { if (hint.textContent === 'Sous-titres non pris en charge') hint.textContent = ''; }, 4000);
                }
            }
        },
        initOverlay: function() {
            if (this._div) return;
            this._div = document.createElement('div');
            this._div.className = 'sub-overlay';
            player.parentNode.appendChild(this._div);
            // Overlay top : pour les cues VTT avec line:N% < 50% (anime signs, on-screen text)
            this._divTop = document.createElement('div');
            this._divTop.className = 'sub-overlay sub-overlay-top';
            player.parentNode.appendChild(this._divTop);
            var self = this;
            function pos() {
                var wr = player.parentNode.getBoundingClientRect(), vr = player.getBoundingClientRect();
                var vw = player.videoWidth, vh = player.videoHeight;
                var below = wr.bottom - vr.bottom, barH = 0, ch = vr.height;
                if (vw && vh && vr.width && vr.height) {
                    var ar = vw / vh, ear = vr.width / vr.height;
                    if (ar > ear) { ch = vr.width / ar; barH = (vr.height - ch) / 2; }
                }
                self._div.style.bottom    = (below + barH + ch * 0.08) + 'px';
                self._div.style.fontSize  = Math.max(13, Math.round(vr.width * 0.025)) + 'px';
                // Overlay top : positionné au-dessus de la zone vidéo (pas du parent)
                var above = vr.top - wr.top;
                self._divTop.style.top      = (above + barH + ch * 0.08) + 'px';
                self._divTop.style.fontSize = self._div.style.fontSize;
            }
            pos();
            player.addEventListener('loadedmetadata', pos);
            player.addEventListener('resize', pos);
            document.addEventListener('fullscreenchange', function() { setTimeout(pos, 50); }, _sig);
            document.addEventListener('webkitfullscreenchange', function() { setTimeout(pos, 50); }, _sig);
            if (window.ResizeObserver) { this._ro = new ResizeObserver(pos); this._ro.observe(player); }
            else { this._resizeHandler = pos; window.addEventListener('resize', pos, _sig); }
            // iOS fullscreen natif : afficher/masquer le <track> (seul moyen d'avoir les sous-titres)
            if (isIOS) {
                player.addEventListener('webkitbeginfullscreen', function() {
                    if (self.cues.length) self._syncTrack();
                    if (self._track) self._track.track.mode = 'showing';
                });
                player.addEventListener('webkitendfullscreen', function() {
                    if (self._track) self._track.track.mode = 'hidden';
                });
            }
        }
    };

    function vttTime(s) {
        var p = s.trim().split(':');
        return p.length === 3 ? +p[0]*3600 + +p[1]*60 + parseFloat(p[2]) : +p[0]*60 + parseFloat(p[1]);
    }
    // Extrait line:N% du timing string. WebVTT spec : line=0..100%
    // (0=top, 100=bottom). Default ≈100% (bottom). On retourne null si absent
    // pour distinguer "explicite=bottom" et "non spécifié".
    function parseVttLine(timingExtras) {
        var m = timingExtras.match(/\bline:(-?\d+(?:\.\d+)?)%/);
        if (m) return parseFloat(m[1]);
        // line:N (sans %) = ligne en valeur entière depuis le bas (-1 = dernière)
        // On le mappe pas pour rester simple : null = default bottom
        return null;
    }
    function parseVTT(text) {
        var cues = [], blocks = text.replace(/\r\n|\r/g,'\n').split(/\n\n+/);
        for (var b = 0; b < blocks.length; b++) {
            var lines = blocks[b].trim().split('\n'), ti = -1;
            for (var l = 0; l < lines.length; l++) { if (lines[l].indexOf(' --> ') !== -1) { ti = l; break; } }
            if (ti < 0) continue;
            var parts = lines[ti].split(' --> ');
            var endAndExtras = parts[1] || '';
            var spaceIdx = endAndExtras.indexOf(' ');
            var endStr = spaceIdx >= 0 ? endAndExtras.slice(0, spaceIdx) : endAndExtras;
            var extras = spaceIdx >= 0 ? endAndExtras.slice(spaceIdx) : '';
            var txt = lines.slice(ti+1).join('\n').trim();
            if (txt) {
                var line = parseVttLine(extras);
                cues.push({
                    start: vttTime(parts[0]),
                    end: vttTime(endStr),
                    text: txt,
                    // top/bottom suffit pour 95% des cas (anime signs au top, dialogue au bottom)
                    pos: (line !== null && line < 50) ? 'top' : 'bottom'
                });
            }
        }
        return cues;
    }

    // ── Seekbar ───────────────────────────────────────────────────────────────
    function updateSeekUI() {
        if (S.duration <= 0 || S.seekPending || S.dragging) return;
        var pos = realTime(), pct = Math.min(100, Math.max(0, pos / S.duration * 100));
        seekFill.style.width  = pct + '%';
        seekThumb.style.left  = pct + '%';
        timeCurrent.textContent = fmtTime(pos);
    }
    function updateBuffered() {
        if (S.duration <= 0 || !player.buffered || !player.buffered.length) return;
        try { seekBuffered.style.width = Math.min(100, (S.offset + player.buffered.end(player.buffered.length - 1)) / S.duration * 100) + '%'; } catch(e) {}
    }
    function getFraction(e) {
        var rect = seekBar.getBoundingClientRect();
        return Math.max(0, Math.min(1, ((e.touches ? e.touches[0].clientX : e.clientX) - rect.left) / rect.width));
    }
    function seekToFraction(frac) { S.seekFrom = null; seekTo(frac * S.duration, SEEK_DEBOUNCE_MS); }
    function seekRelative(delta) {
        var from = seekCo.pending();
        if (from === null) from = realTime();
        var margin = S.confirmed === 'native' ? 0 : SEEK_END_MARGIN_S;
        var t = PlayerSeek.relativeTarget(seekCo.pending(), realTime(), delta, S.duration, margin);
        if (delta > 0 && t <= from) return;
        // A forward jump must move forward: the remux start may need the NEXT keyframe (see PlayerSeek.pickKeyframe).
        // A chain of jumps keeps the position it started from.
        if (delta > 0) { if (S.seekFrom === null) S.seekFrom = from; } else { S.seekFrom = null; }
        seekTo(t, SEEK_STEP_DEBOUNCE_MS);
    }
    function seekTo(t, delayMs) {
        var isNative = S.confirmed === 'native';
        t = isNative ? Math.max(0, Math.min(S.duration, t)) : PlayerSeek.clampTarget(t, S.duration, SEEK_END_MARGIN_S);
        plog('SEEK', fmtTime(t) + ' (' + (t / S.duration * 100).toFixed(0) + '%) mode=' + curMode());
        if (S.dlStop !== null) { S.offset = S.dlStop = t; updateSeekUI(); return; } // stopped by Télécharger: where ▶ will start
        S.seekPending = true;
        var pct = t / S.duration * 100;
        seekFill.style.width = pct + '%'; seekThumb.style.left = pct + '%'; timeCurrent.textContent = fmtTime(t);
        if (isNative) {
            seekCo.cancel();
            S.offset = 0; // safety: ensure no stale offset from an earlier unconfirmed seek
            S.seekFrom = null;
            S.seekPending = false; player.currentTime = t; hint.textContent = '';
            Subs.resetIdx(); Subs._syncTrack();
        } else {
            hint.textContent = 'Chargement \u00E0 ' + fmtTime(t) + '...'; hint.className = 'player-hint';
            clearStallWatchdog();
            seekCo.request(t, curMode() === 'native' ? 300 : delayMs);
        }
    }
    function commitSeek(t) {
        if (PlayerSeek.shouldDropCommit(player.paused, S.remuxWait)) { S.seekPending = false; hint.textContent = ''; return; }
        var from = S.seekFrom; S.seekFrom = null;
        S.failRetries = 0; startStream(t, {forwardFrom: from === null ? undefined : from}); S.seekPending = false;
        hint.textContent = 'Chargement \u00E0 ' + fmtTime(t) + '...'; hint.className = 'player-hint';
    }
    player.addEventListener('timeupdate', function() {
        if (!S.dragging && !S.rafPending) {
            S.rafPending = true;
            requestAnimationFrame(function() { S.rafPending = false; updateSeekUI(); updateTitle(); });
        }
        updateBuffered();
        Subs.render();
        // Watch history : marquer vu à 85% (une seule fois par lecture)
        if (!watchMarked && watchPath && watchCsrf && S.duration > 60) {
            if (realTime() / S.duration >= 0.85) {
                watchMarked = true;
                fetch('/share/ctrl.php?cmd=mark_watched', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({path: watchPath, duration: Math.round(S.duration), csrf_token: watchCsrf})
                }).catch(function(){});
            }
        }
    });
    seekBar.addEventListener('mousedown',  function(e) { if (!S.duration || e.button !== 0) return; S.dragging = true; seekCo.hold(); seekBar.classList.add('dragging'); seekToFraction(getFraction(e)); });
    seekBar.addEventListener('touchstart', function(e) { if (!S.duration || e.touches.length !== 1) return; var rect = seekBar.getBoundingClientRect(); var ty = e.touches[0].clientY; if (ty < rect.top - 10 || ty > rect.bottom + 10) return; e.preventDefault(); S.dragging = true; seekCo.hold(); seekBar.classList.add('dragging'); seekToFraction(getFraction(e)); if (seekTooltip) { var f = getFraction(e); seekTooltip.textContent = fmtTime(f * S.duration); seekTooltip.style.left = (f * 100) + '%'; seekTooltip.style.display = 'block'; } }, {passive:false});
    document.addEventListener('mousemove', function(e) { if (S.dragging) seekToFraction(getFraction(e)); }, _sig);
    seekBar.addEventListener('touchmove', function(e) { if (S.dragging) { e.preventDefault(); seekToFraction(getFraction(e)); if (seekTooltip) { var f = getFraction(e); seekTooltip.textContent = fmtTime(f * S.duration); seekTooltip.style.left = (f * 100) + '%'; seekTooltip.style.display = 'block'; } } }, {passive:false});
    document.addEventListener('mouseup',   function()  { if (S.dragging) { S.dragging = false; seekBar.classList.remove('dragging'); seekCo.release(); } }, _sig);
    function endTouchDrag() { if (S.dragging) { S.dragging = false; seekBar.classList.remove('dragging'); if (seekTooltip) seekTooltip.style.display = 'none'; seekCo.release(); } }
    document.addEventListener('touchend',  endTouchDrag, _sig);
    document.addEventListener('touchcancel', endTouchDrag, _sig);
    var _thumbCache = {};
    var _thumbAbort = null;
    var _thumbDebounce = null;
    seekBar.addEventListener('mousemove', function(e) {
        if (!S.duration || !seekTooltip) return;
        var rect = seekBar.getBoundingClientRect(), frac = Math.max(0, Math.min(1, (e.clientX - rect.left) / rect.width));
        var t = frac * S.duration;
        var span = seekTooltip.querySelector('span');
        if (span) { span.textContent = fmtTime(t); } else { seekTooltip.textContent = fmtTime(t); }
        seekTooltip.style.left = (frac * 100) + '%'; seekTooltip.style.display = 'block';
        clearTimeout(_thumbDebounce);
        _thumbDebounce = setTimeout(function() {
            var ts5 = Math.round(t / 5) * 5;
            if (_thumbCache[ts5]) { _setThumb(seekTooltip, _thumbCache[ts5], fmtTime(t)); return; }
            if (_thumbAbort) { try { _thumbAbort.abort(); } catch(x) {} }
            var ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
            _thumbAbort = ctrl;
            fetch(base + '?' + pp + 'keyframe_thumb=' + ts5.toFixed(0), ctrl ? {signal: ctrl.signal, credentials: 'same-origin'} : {credentials: 'same-origin'})
                .then(function(r) { if (!r.ok || r.status === 204) throw new Error('no-thumb'); return r.blob(); })
                .then(function(blob) {
                    var url = URL.createObjectURL(blob);
                    _thumbCache[ts5] = url;
                    _setThumb(seekTooltip, url, fmtTime(t));
                })
                .catch(function() {});
        }, 100);
    });
    seekBar.addEventListener('mouseleave', function() {
        if (seekTooltip) seekTooltip.style.display = 'none';
        clearTimeout(_thumbDebounce);
    });
    function _setThumb(tooltip, url, label) {
        var img = tooltip.querySelector('img');
        var span = tooltip.querySelector('span');
        if (!img) {
            tooltip.innerHTML = '<img alt=""><span></span>';
            img = tooltip.querySelector('img');
            span = tooltip.querySelector('span');
        }
        img.src = url;
        span.textContent = label;
    }

    // ── Volume ────────────────────────────────────────────────────────────────
    function updateVolUI() {
        var pct = (player.muted ? 0 : player.volume) * 100;
        if (volSlider) { volSlider.value = player.muted ? 0 : player.volume; volSlider.style.setProperty('--vol-pct', pct + '%'); }
        var isMuted = player.muted || player.volume === 0;
        muteBtn.innerHTML = isMuted ? svgMute : svgVol;
        muteBtn.setAttribute('aria-pressed', isMuted ? 'true' : 'false');
        // Icône orange si amplification active
        if (!isMuted && _gainValue > 1) muteBtn.style.color = 'var(--accent, #f0a030)';
        else muteBtn.style.color = '';
    }
    function updateModeUI() {
        if (!modeBtn) return;
        var m = curMode();
        var label = m === 'native' ? 'NATIF' : m === 'remux' ? 'REMUX' : 'x264\u00A0' + S.quality + 'p' + (S.burnSub >= 0 ? '\u00A0\u2605' : '');
        var cls   = m === 'remux' ? 'm-remux' : m === 'transcode' ? 'm-transcode' : 'm-native';
        modeBtn.textContent = label;
        modeBtn.className = 'mode-badge ' + cls;
        syncQualitySelect();
    }

    // ── Probe → sélecteurs de piste ──────────────────────────────────────────
    function normLang(l) {
        var m = {fre:'fra',fr:'fra',en:'eng',jp:'jpn',jap:'jpn',de:'deu',ger:'deu',es:'spa',sp:'spa',it:'ita',pt:'por'};
        l = (l||'').toLowerCase();
        return m[l] !== undefined ? m[l] : l;
    }
    function applyProbe(d) {
        if (!d) return;
        if (d.isMP4) S.isMP4 = true;
        if (d.isMKV) S.isMKV = true;
        var hasControls = false;
        if (d.duration > 0) { S.duration = d.duration; timeTotal.textContent = fmtTime(S.duration); seekBar.style.display = 'flex'; }
        if (d.audio && d.audio.length > 1) {
            hasControls = true;
            var lbl = document.createElement('label'); lbl.textContent = 'Audio :';
            var sel = document.createElement('select'); sel.className = 'track-select'; sel.title = 'Audio'; sel.setAttribute('aria-label', 'Piste audio'); sel.dataset.track = 'audio';
            d.audio.forEach(function(a) { var o = document.createElement('option'); o.value = a.index; o.textContent = a.label; sel.appendChild(o); });
            sel.addEventListener('change', function() {
                S.audioIdx = parseInt(sel.value, 10) || 0;
                // Re-évaluer le mode : natif possible seulement sur piste 0 (serveur sert le fichier brut)
                // Piste non-0 : remux si vidéo compatible (copie vidéo, transcode audio en AAC)
                var bestMode;
                if (S.audioIdx === 0) {
                    var fakeProbe = {}; for (var fk in d) fakeProbe[fk] = d[fk];
                    fakeProbe.audio = d.audio[0] ? [d.audio[0]] : [];
                    bestMode = _chooseModeFromProbe(fakeProbe);
                } else {
                    bestMode = remuxPossible(d) ? 'remux' : 'transcode';
                }
                S.confirmed = S.step = bestMode;
                plog('TRACK', 'audio changed → ' + S.audioIdx + ' mode=' + S.step);
                hint.textContent = bestMode === 'native' ? '' : 'Changement de piste...'; hint.className = bestMode === 'native' ? 'player-hint' : 'player-hint transcoding';
                saveCfg(); startStream(playPos());
            });
            if (!savedCfg) {
                var prefAudio = lsGet('pref_audio', '');
                if (prefAudio) {
                    for (var ai = 0; ai < d.audio.length; ai++) {
                        if (normLang(d.audio[ai].lang) === normLang(prefAudio)) {
                            S.audioIdx = d.audio[ai].index; sel.value = d.audio[ai].index; break;
                        }
                    }
                }
            }
            var grpAudio = document.createElement('div'); grpAudio.className = 'track-group';
            grpAudio.append(lbl, sel);
            var sepA = document.createElement('div'); sepA.className = 'track-sep';
            trackBar.append(sepA, grpAudio);
        }
        if (d.videoHeight > 0) {
            S.videoHeight = d.videoHeight;
            var qs = [480, 576, 720, 1080].filter(function(q) { return q <= S.videoHeight; });
            if (qs.length) {
                if (!savedCfg || savedCfg.quality <= 0 || qs.indexOf(savedCfg.quality) === -1) {
                    var prefQ = parseInt(lsGet('pref_quality', '720'), 10);
                    S.quality = qs.indexOf(prefQ) !== -1 ? prefQ : (qs.indexOf(720) !== -1 ? 720 : qs[qs.length - 1]);
                }
                if (!savedCfg || !savedCfg.filter) {
                    S.filter = lsGet('pref_filter', 'none');
                } else {
                    S.filter = savedCfg.filter;
                }
                hasControls = true;
                var lbl3 = document.createElement('label'); lbl3.textContent = 'Qualit\u00E9 :';
                var sel3 = document.createElement('select'); sel3.className = 'track-select'; sel3.title = 'Qualit\u00E9'; sel3.setAttribute('aria-label', 'Qualit\u00E9 vid\u00E9o'); sel3.dataset.track = 'quality';
                if (REMUX_ENABLED) {
                    // The way back to the remux once a quality was chosen (opt-in browsers only): the source picture, copied.
                    var oR = document.createElement('option'); oR.value = 'remux'; oR.textContent = 'Original (remux)';
                    if (curMode() === 'remux') oR.selected = true;
                    sel3.appendChild(oR);
                }
                qs.forEach(function(q) { var o = document.createElement('option'); o.value = q; o.textContent = q + 'p'; if (q === S.quality && curMode() !== 'remux') o.selected = true; sel3.appendChild(o); });
                sel3.addEventListener('change', function() {
                    if (sel3.value === 'remux') { chooseRemux(); return; }
                    S.quality = parseInt(sel3.value, 10) || 720; S.confirmed = 'transcode'; S.preBurnMode = ''; S.tmpMode = '';
                    plog('TRACK', 'quality changed → ' + S.quality + 'p');
                    hint.textContent = 'Transcodage ' + S.quality + 'p...'; hint.className = 'player-hint transcoding';
                    saveCfg(); startStream(playPos());
                });
                var grpVideo = document.createElement('div'); grpVideo.className = 'track-group';
                grpVideo.append(lbl3, sel3);
                // Sélecteur de filtres
                var lbl4 = document.createElement('label'); lbl4.textContent = 'Filtre :';
                var sel4 = document.createElement('select'); sel4.className = 'track-select'; sel4.title = 'Filtre'; sel4.setAttribute('aria-label', 'Filtre vid\u00E9o'); sel4.dataset.track = 'filter';
                var filters = [{v:'none',t:'Aucun'},{v:'hdr',t:'HDR→SDR'},{v:'anime',t:'Anime'},{v:'detail',t:'Détail'},{v:'night',t:'Nuit'},{v:'deinterlace',t:'Désentrelacé'}];
                filters.forEach(function(f) { var o = document.createElement('option'); o.value = f.v; o.textContent = f.t; if (f.v === S.filter) o.selected = true; sel4.appendChild(o); });
                sel4.addEventListener('change', function() {
                    S.filter = sel4.value || 'none';
                    plog('TRACK', 'filter changed → ' + S.filter);
                    // Si filtre "Aucun" et mode optimal n'est pas transcode, réévaluer
                    if (S.filter === 'none' && probeData) {
                        var optimal = chooseModeFromProbe(probeData);
                        if (optimal !== 'transcode') {
                            S.confirmed = S.step = optimal;
                            hint.textContent = ''; saveCfg(); startStream(playPos()); return;
                        }
                    }
                    S.confirmed = 'transcode'; S.preBurnMode = '';
                    hint.textContent = 'Changement de filtre...'; hint.className = 'player-hint transcoding';
                    saveCfg(); startStream(playPos());
                });
                grpVideo.append(lbl4, sel4);
                var sepV = document.createElement('div'); sepV.className = 'track-sep';
                trackBar.append(sepV, grpVideo);
            }
        }
        if (d.subtitles && d.subtitles.length) {
            hasControls = true;
            d.subtitles.forEach(function(s) { Subs.urls.push(s.type === 'text' ? base + '?' + pp + 'subtitle=' + s.index : null); Subs.types.push(s.type || 'text'); });
            var lbl2 = document.createElement('label'); lbl2.textContent = 'Sous-titres :';
            var selSub = document.createElement('select'); selSub.className = 'track-select'; selSub.title = 'Sous-titres'; selSub.setAttribute('aria-label', 'Sous-titres'); selSub.dataset.track = 'subtitle';
            var off = document.createElement('option'); off.value = '-1'; off.textContent = 'D\u00E9sactiv\u00E9s'; selSub.appendChild(off);
            d.subtitles.forEach(function(s, i) { var o = document.createElement('option'); o.value = i; o.textContent = s.label; selSub.appendChild(o); });
            // Restaurer le dernier sous-titre choisi pour ce fichier
            var subKey = 'player_sub_' + base + (pp ? pp : '');
            var savedSub = lsGet(subKey, '-1');
            var savedSubIdx = parseInt(savedSub, 10);
            if (!isNaN(savedSubIdx) && savedSubIdx >= 0 && savedSubIdx < d.subtitles.length) {
                selSub.value = savedSubIdx;
                Subs.autoLoad(savedSubIdx);
            } else {
                // player_sub_* n'est écrit que si l'utilisateur a choisi explicitement un sous-titre.
                // Absent = jamais choisi → appliquer la préférence globale (intentionnellement asymétrique
                // avec pref_audio qui vérifie !savedCfg, car savedCfg.audio est toujours écrit dès le 1er stream).
                var prefSubs = lsGet('pref_subs', 'off');
                if (prefSubs && prefSubs !== 'off') {
                    for (var si = 0; si < d.subtitles.length; si++) {
                        if (d.subtitles[si].type !== 'unknown' && normLang(d.subtitles[si].lang) === normLang(prefSubs)) {
                            selSub.value = si; Subs.autoLoad(si); break;
                        }
                    }
                }
            }
            selSub.addEventListener('change', function() {
                var idx = parseInt(selSub.value, 10);
                if (isNaN(idx)) idx = -1;
                lsSet(subKey, idx);
                Subs.load(idx);
            });
            var grpSub = document.createElement('div'); grpSub.className = 'track-group';
            grpSub.append(lbl2, selSub);
            var sepS = document.createElement('div'); sepS.className = 'track-sep';
            trackBar.append(sepS, grpSub);
        }
        if (hasControls) trackBar.style.display = 'flex';
    }

    // ── Contrôles vidéo ───────────────────────────────────────────────────────
    if (isVideo) {
        ctrlRow.style.display = 'flex';
        document.getElementById('seek-time').style.display = 'flex';
        // Play/pause
        var svgPauseIcon = '<svg viewBox="0 0 24 24" fill="currentColor"><rect x="6" y="4" width="4" height="16"/><rect x="14" y="4" width="4" height="16"/></svg>';
        var svgPlayIcon  = '<svg viewBox="0 0 24 24" fill="currentColor"><polygon points="5 3 19 12 5 21 5 3"/></svg>';
        var playIconEl = document.getElementById('play-icon-overlay');
        var osd = document.getElementById('vol-osd');
        var osdTimer = null;
        function showVolOsd() {
            var pct = getEffectivePct();
            var icon = player.muted || pct === 0 ? '\uD83D\uDD07' : pct < 50 ? '\uD83D\uDD09' : pct > 100 ? '\uD83D\uDD0A\uD83D\uDD0A' : '\uD83D\uDD0A';
            osd.textContent = icon + ' ' + pct + '%';
            osd.classList.add('visible');
            clearTimeout(osdTimer);
            osdTimer = setTimeout(function() { osd.classList.remove('visible'); }, 1500);
        }
        function showSeekOsd(delta) {
            var icon = delta > 0 ? '\u23E9' : '\u23EA';
            osd.textContent = icon + ' ' + (delta > 0 ? '+' : '') + delta + 's';
            osd.classList.add('visible');
            clearTimeout(osdTimer);
            osdTimer = setTimeout(function() { osd.classList.remove('visible'); }, 800);
        }
        var popTimer = null;
        function showPlayIcon(pausing) {
            clearTimeout(popTimer);
            playIconEl.innerHTML = pausing ? svgPauseIcon : svgPlayIcon;
            playIconEl.classList.remove('pop-pause', 'pop-play', 'visible');
            void playIconEl.offsetWidth;
            playIconEl.classList.add(pausing ? 'pop-pause' : 'pop-play');
            if (!pausing) popTimer = setTimeout(function() { playIconEl.classList.remove('pop-play'); }, 450);
        }
        // Click/tap sur la zone vidéo : simple = pause/play, double = fullscreen+play/pause
        // Play/pause immédiat au premier tap (pas de setTimeout — requis pour iOS user gesture)
        // Double-tap détecté par timestamp : annule l'action du premier + toggle fullscreen
        var clickArea = document.getElementById('video-click-area');
        var lastClickTime = 0;
        var wasPausedBeforeTap = false;
        var singleTapTimer = null;
        clickArea.addEventListener('click', function() {
            var now = Date.now();
            var isDouble = now - lastClickTime < 300;
            lastClickTime = isDouble ? 0 : now;
            if (isDouble) {
                // Double-tap : annuler le play/pause du premier tap, toggle fullscreen
                clearTimeout(singleTapTimer);
                // Sur iOS : toggle fullscreen d'abord — le user gesture est consommé par play()/pause()
                // ce qui fait échouer webkitEnterFullscreen si on l'appelle après
                if (isIOS) { toggleFs(); return; }
                // Undo first click's play/pause
                if (wasPausedBeforeTap) { player.pause(); showPlayIcon(true); }
                else { playIconEl.classList.remove('visible','pop-pause','pop-play'); player.play().catch(function(){}); }
                toggleFs();
            } else if (isIOS) {
                // iOS : play/pause immédiat (exige play() dans le user gesture synchrone)
                wasPausedBeforeTap = player.paused;
                if (player.paused) { playIconEl.classList.remove('visible','pop-pause','pop-play'); player.play().catch(function(){}); }
                else               { player.pause(); showPlayIcon(true); }
            } else {
                // Desktop/Android : délai pour éviter le flash play→pause→fullscreen
                wasPausedBeforeTap = player.paused;
                singleTapTimer = setTimeout(function() {
                    if (wasPausedBeforeTap) { playIconEl.classList.remove('visible','pop-pause','pop-play'); player.play().catch(function(){}); }
                    else                    { player.pause(); showPlayIcon(true); }
                }, 200);
            }
        });
        // Touch-seek : swipe horizontal +-10s
        (function() {
            var touchStartX = 0, touchStartY = 0, swiping = false;
            clickArea.addEventListener('touchstart', function(e) {
                if (e.touches.length !== 1) return;
                touchStartX = e.touches[0].clientX; touchStartY = e.touches[0].clientY; swiping = false;
            }, {passive: true});
            clickArea.addEventListener('touchmove', function(e) {
                if (!touchStartX || e.touches.length !== 1) return;
                var dx = e.touches[0].clientX - touchStartX, dy = e.touches[0].clientY - touchStartY;
                if (!swiping && Math.abs(dx) > 30 && Math.abs(dx) > Math.abs(dy) * 2) swiping = true;
            }, {passive: true});
            clickArea.addEventListener('touchend', function(e) {
                if (!swiping) { touchStartX = 0; return; }
                var dx = e.changedTouches[0].clientX - touchStartX;
                touchStartX = 0; swiping = false;
                if (Math.abs(dx) < 30 || !S.duration) return;
                e.preventDefault();
                var skip = dx > 0 ? 10 : -10;
                osd.textContent = (skip > 0 ? '+' : '') + skip + 's'; osd.classList.add('visible');
                clearTimeout(osdTimer); osdTimer = setTimeout(function() { osd.classList.remove('visible'); }, 800);
                seekRelative(skip);
            });
        })();

        // Double-tap mobile : zones gauche/droite pour −10s/+10s
        (function() {
            if (!('ontouchstart' in window)) return; // desktop : skip
            var lastTouchTime = 0, lastTouchX = 0;
            var dtFlash = document.createElement('div');
            dtFlash.className = 'dt-flash';
            clickArea.appendChild(dtFlash);

            clickArea.addEventListener('touchstart', function(e) {
                if (e.touches.length !== 1) return;
                var now = Date.now();
                var tx = e.touches[0].clientX;
                if (now - lastTouchTime < 250 && Math.abs(tx - lastTouchX) < 60) {
                    // Double-tap détecté
                    e.preventDefault(); // annule le click qui suivrait
                    lastTouchTime = 0; // reset pour éviter triple-tap
                    var rect = clickArea.getBoundingClientRect();
                    var isRight = (tx - rect.left) > rect.width / 2;
                    var skip = isRight ? 10 : -10;
                    if (!S.duration) return;
                    seekRelative(skip);
                    osd.textContent = (skip > 0 ? '+' : '') + skip + 's';
                    osd.classList.add('visible');
                    clearTimeout(osdTimer);
                    osdTimer = setTimeout(function() { osd.classList.remove('visible'); }, 800);
                    // Flash animation
                    dtFlash.textContent = (skip > 0 ? '+10s ▶▶' : '◄◄ −10s');
                    dtFlash.style.left = isRight ? '60%' : '10%';
                    dtFlash.classList.add('dt-flash-active');
                    setTimeout(function() { dtFlash.classList.remove('dt-flash-active'); }, 600);
                } else {
                    lastTouchTime = now;
                    lastTouchX = tx;
                }
            }, {passive: false});
        })();
        playBtn.addEventListener('click', function() {
            if (player.paused) { playIconEl.classList.remove('visible','pop-pause','pop-play'); player.play().catch(function(){}); }
            else               player.pause();
        });
        player.addEventListener('play',    function() { playBtn.innerHTML = svgPause; playBtn.setAttribute('aria-pressed', 'true'); updateTitle(); });
        player.addEventListener('playing', function() { playBtn.innerHTML = svgPause; playBtn.setAttribute('aria-pressed', 'true'); playIconEl.classList.remove('visible', 'pop-pause'); if (isFs()) showFsControls(); });
        player.addEventListener('pause',   function() { playBtn.innerHTML = svgPlay; playBtn.setAttribute('aria-pressed', 'false'); playIconEl.innerHTML = svgPauseIcon; playIconEl.classList.remove('pop-pause','pop-play'); playIconEl.classList.add('visible'); updateTitle(); });
        player.addEventListener('waiting', function() { playBtn.innerHTML = svgPause; playBtn.setAttribute('aria-pressed', 'true'); });
        player.addEventListener('ended',   function() { playBtn.innerHTML = svgPlay; playBtn.setAttribute('aria-pressed', 'false'); document.title = originalTitle; });
        // Fullscreen
        if (fsBtn) fsBtn.addEventListener('click', toggleFs);
        // Zoom
        if (zoomBtn) zoomBtn.addEventListener('click', toggleZoom);
        // Picture-in-Picture (standard API + fallback iOS webkitPresentationMode)
        var hasPip = document.pictureInPictureEnabled;
        var hasIosPip = !hasPip && isIOS && typeof player.webkitSetPresentationMode === 'function';
        if (pipBtn && (hasPip || hasIosPip)) {
            pipBtn.style.display = '';
            pipBtn.addEventListener('click', function() {
                if (hasIosPip) {
                    player.webkitSetPresentationMode(player.webkitPresentationMode === 'picture-in-picture' ? 'inline' : 'picture-in-picture');
                } else {
                    if (document.pictureInPictureElement) document.exitPictureInPicture().catch(function(){});
                    else player.requestPictureInPicture().catch(function(){});
                }
            });
        }
        // Volume
        // WebAudio GainNode — lazy init au premier geste volume utilisateur
        var _audioCtx = null, _gainNode = null, _gainValue = 1;

        function _initGain() {
            if (_audioCtx) return;
            try {
                _audioCtx = new (window.AudioContext || window.webkitAudioContext)();
                var src = _audioCtx.createMediaElementSource(player);
                _gainNode = _audioCtx.createGain();
                _gainNode.gain.value = _gainValue;
                src.connect(_gainNode);
                _gainNode.connect(_audioCtx.destination);
            } catch(e) { _audioCtx = null; _gainNode = null; }
        }

        function setGain(v) {
            _gainValue = Math.max(1, Math.min(2, v));
            if (_gainNode) _gainNode.gain.value = _gainValue;
            lsSet('sb_volume_gain', _gainValue);
        }

        function getEffectivePct() {
            return player.muted ? 0 : Math.round(player.volume * _gainValue * 100);
        }

        var savedVol = parseFloat(lsGet('player_volume', '1'));
        player.volume = isNaN(savedVol) ? 1 : Math.max(0, Math.min(1, savedVol));
        player.muted  = lsGet('player_muted', 'false') === 'true';
        var savedGain = parseFloat(lsGet('sb_volume_gain', '1'));
        if (!isNaN(savedGain) && savedGain > 1) {
            _gainValue = Math.min(2, savedGain);
            // Le GainNode sera initialisé au premier geste (lazy), mais on préserve la valeur
        }
        updateVolUI(); // also sets muteBtn aria-pressed via isMuted
        playBtn.setAttribute('aria-pressed', player.paused ? 'false' : 'true');
        if (fsBtn) fsBtn.setAttribute('aria-pressed', 'false');
        // iOS Safari ignore player.volume/muted via JS — cacher les contrôles volume
        if (isIOS) {
            muteBtn.style.display = 'none';
            var volWrap = muteBtn.closest('.vol-wrap') || (volSlider ? volSlider.parentNode : null);
            if (volWrap) volWrap.style.display = 'none';
        }
        player.addEventListener('volumechange', updateVolUI);
        muteBtn.addEventListener('click', function() {
            _initGain(); // lazy init au premier geste volume
            player.muted = !player.muted;
            lsSet('player_muted', player.muted);
            updateVolUI();
            showVolOsd();
        });
        var volSaveTimer = null;
        if (volSlider) volSlider.addEventListener('input', function() {
            _initGain(); // lazy init au premier geste volume
            player.volume = parseFloat(volSlider.value);
            player.muted  = player.volume === 0;
            updateVolUI();
            showVolOsd();
            clearTimeout(volSaveTimer);
            volSaveTimer = setTimeout(function() {
                lsSet('player_volume', player.volume);
                lsSet('player_muted',  player.muted);
            }, 500);
        });
        // Molette : volume (pas sur iOS — volume contrôlé par boutons physiques uniquement)
        function handleWheelVolume(e) {
            var inverted = !!e.webkitDirectionInvertedFromDevice; // Safari trackpad: natural scroll inversion
            var dx = e.deltaX, dy = -e.deltaY;
            if (inverted) { dx = -dx; dy = -dy; }
            var direction = Math.sign(Math.abs(dx) > Math.abs(dy) ? dx : dy);
            if (!direction) return;

            // Si on est à 100% et direction monte → amplification GainNode
            if (direction === 1 && player.volume >= 1 && !player.muted) {
                _initGain();
                setGain(_gainValue + 0.1);
                updateVolUI(); showVolOsd();
                e.preventDefault();
                return;
            }
            // Si on descend et gain > 1 → réduire le gain d'abord
            if (direction === -1 && _gainValue > 1) {
                setGain(_gainValue - 0.1);
                if (_gainValue <= 1) { _gainValue = 1; if (_gainNode) _gainNode.gain.value = 1; }
                updateVolUI(); showVolOsd();
                clearTimeout(volSaveTimer);
                volSaveTimer = setTimeout(function() { lsSet('sb_volume_gain', _gainValue); }, 500);
                e.preventDefault();
                return;
            }

            var next = Math.min(1, Math.max(0, player.volume + direction * 0.02));
            player.volume = next;
            player.muted = next === 0;
            updateVolUI();
            showVolOsd();
            clearTimeout(volSaveTimer);
            volSaveTimer = setTimeout(function() {
                lsSet('player_volume', player.volume);
                lsSet('player_muted', player.muted);
            }, 500);
            if ((direction === 1 && next < 1) || (direction === -1 && next > 0))
                e.preventDefault();
        }
        if (!isIOS) playerCard.addEventListener('wheel', handleWheelVolume, { passive: false });
        // Vitesse
        var speeds = [0.5, 0.75, 1, 1.5, 2];
        var savedSpd = parseFloat(lsGet('player_speed', '1'));
        var speedIdx = speeds.indexOf(savedSpd); if (speedIdx < 0) speedIdx = speeds.indexOf(1);
        S.speed = speeds[speedIdx];
        if (speedBtn) { speedBtn.textContent = S.speed + '\u00D7'; speedBtn.addEventListener('click', function() {
            speedIdx = (speedIdx + 1) % speeds.length; S.speed = speeds[speedIdx];
            player.playbackRate = S.speed; speedBtn.textContent = S.speed + '\u00D7';
            lsSet('player_speed', S.speed);
            if (S.speed > 1 && S.confirmed && S.confirmed !== 'native') {
                osd.textContent = S.speed + '\u00D7 \u2014 le buffer peut se vider en transcode';
                osd.classList.add('visible');
                clearTimeout(osdTimer); osdTimer = setTimeout(function() { osd.classList.remove('visible'); }, 2500);
            }
        }); }
        // iOS Safari ignore playbackRate sur HLS — masquer le bouton vitesse
        if (isIOS && speedBtn) speedBtn.style.display = 'none';
        // ── Continue Watching (localStorage) ─────────────────────────────────
        var CW_KEY = 'sharebox_continue_watching';
        var cwLastSave = 0;
        function saveContinueWatching() {
            if (!isVideo || S.duration < 60) return;
            var t = realTime();
            if (t < 10) return; // don't save if barely started
            var pct = t / S.duration;
            if (pct > 0.95) {
                // Finished — remove entry
                try {
                    var items = JSON.parse(localStorage.getItem(CW_KEY) || '[]');
                    var playUrl = base + '?' + (PLAYER_CONFIG.pp || '') + 'play=1';
                    items = items.filter(function(i) { return i.path !== playUrl; });
                    localStorage.setItem(CW_KEY, JSON.stringify(items));
                } catch(e) {}
                return;
            }
            var now = Date.now();
            if (now - cwLastSave < 4000) return; // throttle: at most once per 4s
            cwLastSave = now;
            try {
                items = JSON.parse(localStorage.getItem(CW_KEY) || '[]');
                playUrl = base + '?' + (PLAYER_CONFIG.pp || '') + 'play=1';
                var current = {
                    path: playUrl,
                    filename: originalTitle || document.title,
                    position: Math.round(t),
                    duration: Math.round(S.duration),
                    timestamp: now
                };
                items = items.filter(function(i) { return i.path !== playUrl; });
                items.unshift(current);
                if (items.length > 8) items = items.slice(0, 8);
                localStorage.setItem(CW_KEY, JSON.stringify(items));
            } catch(e) {}
        }

        // Sauvegarde de position toutes les 15s (30s min, 30s avant fin)
        S.positionSaveInterval = setInterval(function() {
            if (player.paused || S.duration <= 0) return;
            var t = realTime();
            if (t > 30 && t < S.duration - 30) { lsSet(posKey, t.toFixed(0)); saveCfg(); }
            else if (t >= S.duration - 30)      { lsSet(posKey, '0'); clearCfg(); }
            saveContinueWatching();
        }, 15000);
        // Sauvegarder aussi quand l'onglet passe en arrière-plan (contourne le timer throttling)
        document.addEventListener('visibilitychange', function() {
            if (document.hidden && !player.paused && S.duration > 0) {
                var t = realTime();
                if (t > 30 && t < S.duration - 30) { lsSet(posKey, t.toFixed(0)); saveCfg(); }
                saveContinueWatching();
            }
        });
        // Sauvegarder à la pause
        player.addEventListener('pause', function() { saveContinueWatching(); });
        // Auto-next épisode
        var autoNextEl = null;
        if (dlBtn) dlBtn.addEventListener('click', function() { if (autoNextEl) autoNextEl.remove(); }); // its countdown is stopped too
        player.addEventListener('ended', function() {
            lsSet(posKey, '0'); clearCfg();
            if (!episodeNav.next) return;
            if (autoNextEl) autoNextEl.remove();
            var overlay = document.createElement('div');
            autoNextEl = overlay;
            overlay.className = 'autonext-overlay';
            var t1 = document.createElement('div'); t1.className = 'autonext-title'; t1.textContent = '\u00c9pisode suivant';
            var t2 = document.createElement('div'); t2.className = 'autonext-name'; t2.textContent = episodeNav.next.name;
            var t3 = document.createElement('div'); t3.className = 'autonext-countdown';
            var remaining = 8;
            t3.textContent = 'Lecture dans ' + remaining + 's\u2026';
            // Preload probe du prochain épisode pour que le cache soit chaud
            if (episodeNav.next && episodeNav.next.url) {
                var nextProbeUrl = episodeNav.next.url + (episodeNav.next.url.indexOf('?') !== -1 ? '&' : '?') + 'probe=1&noprecache=1'; // warm the probe only: no whole-file subtitle read of a file not played yet
                fetch(nextProbeUrl, {credentials: 'same-origin'}).catch(function(){});
            }
            var acts = document.createElement('div'); acts.className = 'autonext-actions';
            var playNow = document.createElement('button'); playNow.className = 'an-play'; playNow.textContent = 'Lire maintenant';
            var cancel = document.createElement('button'); cancel.className = 'an-cancel'; cancel.textContent = 'Annuler';
            acts.appendChild(playNow); acts.appendChild(cancel);
            overlay.appendChild(t1); overlay.appendChild(t2); overlay.appendChild(t3); overlay.appendChild(acts);
            player.parentNode.appendChild(overlay);
            if (S.autoNextTimer) clearInterval(S.autoNextTimer);
            S.autoNextTimer = setInterval(function() {
                remaining--;
                if (remaining <= 0) { clearInterval(S.autoNextTimer); S.autoNextTimer = null; navigateEpisode('next'); }
                else t3.textContent = 'Lecture dans ' + remaining + 's\u2026';
            }, 1000);
            playNow.addEventListener('click', function() { clearInterval(S.autoNextTimer); S.autoNextTimer = null; navigateEpisode('next'); });
            cancel.addEventListener('click', function() { clearInterval(S.autoNextTimer); S.autoNextTimer = null; overlay.remove(); });
        });
        window.addEventListener('pagehide', function() {
            var t = realTime();
            if (S.duration > 0 && t > 30 && t < S.duration - 60) { lsSet(posKey, t.toFixed(0)); saveCfg(); }
            saveContinueWatching();
            clearStallWatchdog(); clearTimeout(stableTimer);
        }, _sig);
        // Retry deferred quand l'onglet redevient visible
        document.addEventListener('visibilitychange', function() {
            if (!document.hidden && S.hasFailed && !player.paused) {
                plog('EVENT', 'tab visible again, retrying after deferred error');
                S.hasFailed = false;
                startStream(playPos());
            }
        }, _sig);

        // Bouton Resync
        var resyncBtn = document.createElement('button');
        resyncBtn.className = 'player-btn'; resyncBtn.title = 'Resynchroniser son et image';
        resyncBtn.innerHTML = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/></svg> Resync';
        resyncBtn.addEventListener('click', function() {
            if (S.confirmed === 'native') { player.currentTime = Math.max(0, player.currentTime - 3); return; }
            hint.textContent = 'Resync...'; hint.className = 'player-hint';
            fetch(base + '?' + pp + 'probe=1&refresh=1', {credentials: 'same-origin'})
                .then(function() {
                    lsSet(posKey, realTime().toFixed(1));
                    location.reload();
                })
                .catch(function() { startStream(playPos()); });
        });
        var grpPlayback = document.createElement('div'); grpPlayback.className = 'track-group';
        grpPlayback.appendChild(resyncBtn);
        trackBar.appendChild(grpPlayback);
        // Badge mode courant — cliquable pour forcer un mode
        modeBtn = document.createElement('span');
        modeBtn.title = 'Cliquer pour changer le mode de lecture';
        updateModeUI();
        modeBtn.addEventListener('click', function() {
            var pos = playPos(), m = curMode();
            S.preBurnMode = ''; S.pageSticky = false; // an explicit choice of the viewer
            if (S.tmpMode) { S.tmpMode = ''; S.step = S.confirmed = 'transcode'; } // the passing transcode becomes what the label says
            // Cycle : native → [remux si possible] → x264-480p → … → x264-max → native (ou remux si le fichier n'est pas lisible en natif)
            var allQ = [480, 576, 720, 1080].filter(function(q) { return q <= (S.videoHeight || 1080); });
            var probeNative = probeData ? chooseModeFromProbe(probeData) === 'native' : true;
            if (m === 'native')         { S.step = S.confirmed = (probeData && remuxPossible(probeData)) ? 'remux' : 'transcode'; S.quality = allQ[0] || 480; }
            else if (m === 'remux')     { S.step = S.confirmed = 'transcode'; S.quality = allQ[0] || 480; }
            else {
                var qi = allQ.indexOf(S.quality);
                if (qi < 0) { S.quality = allQ[0] || 480; }
                else if (qi < allQ.length - 1) { S.quality = allQ[qi + 1]; }
                else if (probeNative) { S.step = S.confirmed = 'native'; S.quality = 720; S.filter = 'none'; var fSel = trackBar.querySelector('select[data-track="filter"]'); if (fSel) fSel.value = 'none'; saveCfg(); startStream(pos); return; }
                else if (REMUX_ENABLED && probeData && PlayerSeek.remuxEligible(probeData, {maxKbps: REMUX_MAX_KBPS, burnSub: -1, filter: 'none', audioIdx: S.audioIdx, hls: useHLS})) { chooseRemux(); return; } // not native: the cycle comes back through the remux
                else { S.quality = allQ[0] || 480; } // Boucle sur les qualités sans passer par natif
            }
            // Reset burnSub et stallCount (éviter que les stalls du mode précédent imposent un long timeout)
            S.stallCount = 0;
            if (S.burnSub >= 0) { S.burnSub = -1; Subs.cues = []; if (Subs._div) Subs._div.textContent = ''; }
            // Synchroniser le sélecteur de qualité
            var qSel = trackBar.querySelector('select[data-track="quality"]');
            if (qSel) qSel.value = S.quality;
            hint.textContent = ''; updateModeUI(); saveCfg(); startStream(pos);
        });
        grpPlayback.appendChild(modeBtn); trackBar.style.display = 'flex';
        // Overlay raccourcis clavier (touche ?)
        var kbStyle = document.createElement('style');
        kbStyle.textContent = '#kb-overlay{position:fixed;inset:0;z-index:200;background:rgba(0,0,0,.75);display:flex;align-items:center;justify-content:center;-webkit-backdrop-filter:blur(4px);backdrop-filter:blur(4px)}#kb-overlay.hidden{display:none}#kb-card{background:#1a1d28;border:1px solid rgba(255,255,255,.1);border-radius:10px;padding:1.5rem 2rem;min-width:270px}#kb-card h3{font-size:.8rem;font-weight:700;color:#8b90a0;text-transform:uppercase;letter-spacing:.07em;margin-bottom:.85rem}.kb-row{display:flex;align-items:center;justify-content:space-between;padding:.27rem 0;border-bottom:1px solid rgba(255,255,255,.055);font-size:.81rem;gap:1.2rem}.kb-row:last-child{border-bottom:none}.kb-key{font-family:monospace;background:rgba(255,255,255,.07);border:1px solid rgba(255,255,255,.12);border-radius:4px;padding:.13rem .48rem;font-size:.72rem;color:#e8eaf0;white-space:nowrap;flex-shrink:0}.kb-desc{color:#8b90a0}';
        document.head.appendChild(kbStyle);
        var kbOverlay = document.createElement('div');
        kbOverlay.id = 'kb-overlay';
        kbOverlay.classList.add('hidden');
        var kbCard = document.createElement('div');
        kbCard.id = 'kb-card';
        var kbTitle = document.createElement('h3');
        kbTitle.textContent = 'Raccourcis clavier';
        kbCard.appendChild(kbTitle);
        var kbShortcuts = [['Espace / K','Lecture / Pause'],['← →','\u221210s / +10s'],['J / L','\u221230s / +30s'],
         ['\u2191 \u2193','Volume \u00B15\u00A0%'],['0\u20139','Aller \u00e0 N\u00d710\u00a0%'],
         ['F','Plein \u00e9cran'],['Z','Zoom (Fit/Fill/Stretch)'],['P','Picture-in-Picture'],['M','Muet'],['R','Resync son/image'],[', / .','Vitesse \u22120.25\u00d7 / +0.25\u00d7'],['?','Cette aide']];
        if (episodeNav.prev || episodeNav.next) kbShortcuts.push(['N / B','\u00c9pisode suivant / pr\u00e9c\u00e9dent']);
        kbShortcuts.forEach(function(r) {
            var row = document.createElement('div'); row.className = 'kb-row';
            var key = document.createElement('span'); key.className = 'kb-key'; key.textContent = r[0];
            var desc = document.createElement('span'); desc.className = 'kb-desc'; desc.textContent = r[1];
            row.appendChild(key); row.appendChild(desc); kbCard.appendChild(row);
        });
        kbOverlay.appendChild(kbCard);
        document.body.appendChild(kbOverlay);
        kbOverlay.addEventListener('click', function() { kbOverlay.classList.add('hidden'); });
        // Raccourcis clavier
        document.addEventListener('keydown', function(e) {
            if (e.target && (e.target.tagName === 'INPUT' || e.target.tagName === 'SELECT' || e.target.tagName === 'TEXTAREA')) return;
            if (e.ctrlKey || e.metaKey || e.altKey) return;
            if (e.key === ' ' || e.key === 'k') {
                e.preventDefault();
                if (player.paused) { playIconEl.classList.remove('visible','pop-pause','pop-play'); player.play().catch(function(){}); }
                else { player.pause(); showPlayIcon(true); }
            }
            else if (e.key === 'ArrowLeft') {
                e.preventDefault();
                if (S.duration) { seekRelative(-10); showSeekOsd(-10); }
            }
            else if (e.key === 'ArrowRight') {
                e.preventDefault();
                if (S.duration) { seekRelative(+10); showSeekOsd(+10); }
            }
            else if (e.key === 'j' || e.key === 'J') {
                e.preventDefault();
                if (S.duration) { seekRelative(-30); showSeekOsd(-30); }
            }
            else if (e.key === 'l' || e.key === 'L') {
                e.preventDefault();
                if (S.duration) { seekRelative(+30); showSeekOsd(+30); }
            }
            else if (e.key === 'ArrowUp') {
                e.preventDefault();
                player.volume = Math.min(1, player.volume + 0.05);
                player.muted = false;
                lsSet('player_volume', player.volume);
                lsSet('player_muted', false);
                updateVolUI(); showVolOsd();
            }
            else if (e.key === 'ArrowDown') {
                e.preventDefault();
                player.volume = Math.max(0, player.volume - 0.05);
                player.muted = player.volume === 0;
                lsSet('player_volume', player.volume);
                lsSet('player_muted', player.muted);
                updateVolUI(); showVolOsd();
            }
            else if (e.key === 'f' || e.key === 'F') { e.preventDefault(); toggleFs(); }
            else if (e.key === 'm' || e.key === 'M') {
                e.preventDefault();
                player.muted = !player.muted;
                lsSet('player_muted', player.muted);
                updateVolUI(); showVolOsd();
            }
            else if (e.key >= '0' && e.key <= '9' && S.duration) {
                e.preventDefault();
                seekToFraction(parseInt(e.key) / 10);
            }
            else if (e.key === 'r' || e.key === 'R') {
                e.preventDefault();
                if (S.confirmed === 'native') { player.currentTime = Math.max(0, player.currentTime - 3); }
                else { hint.textContent = 'Resync...'; hint.className = 'player-hint'; startStream(playPos()); }
            }
            else if (e.key === 'p' || e.key === 'P') {
                e.preventDefault();
                if (hasIosPip) {
                    player.webkitSetPresentationMode(player.webkitPresentationMode === 'picture-in-picture' ? 'inline' : 'picture-in-picture');
                } else if (document.pictureInPictureEnabled) {
                    if (document.pictureInPictureElement) document.exitPictureInPicture().catch(function(){});
                    else player.requestPictureInPicture().catch(function(){});
                }
            }
            else if (e.key === 'z' || e.key === 'Z') {
                e.preventDefault();
                toggleZoom();
            }
            else if (e.key === '>' || e.key === '.') {
                e.preventDefault();
                S.speed = parseFloat(Math.min(2, S.speed + 0.25).toFixed(2));
                player.playbackRate = S.speed;
                if (speedBtn) speedBtn.textContent = S.speed + '×';
                lsSet('player_speed', S.speed);
                osd.textContent = S.speed + '×'; osd.classList.add('visible');
                clearTimeout(osdTimer); osdTimer = setTimeout(function() { osd.classList.remove('visible'); }, 1000);
            }
            else if (e.key === '<' || e.key === ',') {
                e.preventDefault();
                S.speed = parseFloat(Math.max(0.5, S.speed - 0.25).toFixed(2));
                player.playbackRate = S.speed;
                if (speedBtn) speedBtn.textContent = S.speed + '×';
                lsSet('player_speed', S.speed);
                osd.textContent = S.speed + '×'; osd.classList.add('visible');
                clearTimeout(osdTimer); osdTimer = setTimeout(function() { osd.classList.remove('visible'); }, 1000);
            }
            else if ((e.key === 'n' || e.key === 'N') && episodeNav.next) {
                e.preventDefault(); navigateEpisode('next');
            }
            else if ((e.key === 'b' || e.key === 'B') && episodeNav.prev) {
                e.preventDefault(); navigateEpisode('prev');
            }
            else if (e.key === '?') {
                e.preventDefault();
                kbOverlay.classList.toggle('hidden');
            }
            else if (e.key === 'Escape') {
                if (!kbOverlay.classList.contains('hidden')) { e.preventDefault(); kbOverlay.classList.add('hidden'); }
            }
        }, _sig);
    }

    // ── Restauration config sauvegardée ────────────────────────────────────
    // Appelé AVANT applyProbe pour que les sélecteurs soient construits avec les bonnes valeurs.
    // Ne touche pas burnSub : celui-ci est restauré via player_sub_* dans applyProbe → Subs.load.
    function restoreCfg() {
        if (!savedCfg) return;
        plog('CONFIG', 'restoreCfg from localStorage', savedCfg);
        if (savedCfg.audio >= 0)   S.audioIdx = savedCfg.audio;
        if (savedCfg.quality > 0)  S.quality  = savedCfg.quality;
        if (savedCfg.mode) {
            // Vérifier compatibilité du mode sauvegardé avec le probe actuel
            // (évite un 415 si l'épisode suivant est MP4 et le mode sauvegardé est "remux")
            if (probeData) {
                var optimalMode = _chooseModeFromProbe(probeData);
                if (savedCfg.mode === 'remux' && !remuxPossible(probeData)) {
                    plog('CONFIG', 'saved mode remux but remux disabled or not possible here → ' + optimalMode);
                    S.step = S.confirmed = optimalMode;
                } else if (savedCfg.mode === 'native' && optimalMode !== 'native') {
                    plog('CONFIG', 'saved mode native but probe says ' + optimalMode);
                    S.step = S.confirmed = optimalMode;
                } else {
                    S.step = S.confirmed = savedCfg.mode;
                }
            } else {
                S.step = S.confirmed = savedCfg.mode;
            }
        }
    }
    // Synchroniser les sélecteurs UI après applyProbe (qui les construit)
    function restoreCfgUI() {
        if (!savedCfg) return;
        var audioSel = trackBar.querySelector('select[data-track="audio"]');
        if (audioSel) {
            if (audioSel.querySelector('option[value="' + S.audioIdx + '"]')) {
                audioSel.value = S.audioIdx;
            } else {
                // Piste audio invalide (fichier différent) → reset à la première disponible
                S.audioIdx = parseInt(audioSel.value, 10) || 0;
                plog('CONFIG', 'audio index ' + savedCfg.audio + ' invalid → reset to ' + S.audioIdx);
            }
        }
        var qualSel = trackBar.querySelector('select[data-track="quality"]');
        if (qualSel) {
            if (qualSel.querySelector('option[value="' + S.quality + '"]')) {
                qualSel.value = S.quality;
            } else {
                // Qualité invalide → reset à la valeur courante du sélecteur
                S.quality = parseInt(qualSel.value, 10) || 720;
                plog('CONFIG', 'quality ' + savedCfg.quality + ' invalid → reset to ' + S.quality);
            }
        }
        updateModeUI();
    }

    // ── Démarrage ─────────────────────────────────────────────────────────────
    // Stratégie probe-first : on attend le probe pour choisir le bon mode d'emblée.
    // Si probe > 2s (cache froid, ffprobe lent) → fallback natif immédiat.
    // Sur cache chaud (SQLite) le probe revient en < 100ms → mode optimal sans faux départ.
    Subs.initOverlay();
    // Bandeau reprise
    var probeData = null;
    function showResumeBanner(pos, onResume) {
        var banner = document.createElement('div');
        banner.className = 'resume-banner';
        banner.textContent = 'Reprendre \u00e0 ' + fmtTime(pos) + '\u00a0?';
        var yesBtn = document.createElement('button');
        yesBtn.className = 'resume-yes';
        yesBtn.textContent = 'Reprendre';
        var noBtn = document.createElement('button');
        noBtn.className = 'resume-no';
        noBtn.textContent = 'D\u00e9but';
        banner.appendChild(yesBtn);
        banner.appendChild(noBtn);
        player.parentNode.appendChild(banner);
        yesBtn.addEventListener('click', function() { banner.remove(); onResume(pos); });
        noBtn.addEventListener('click', function() {
            banner.remove(); lsSet(posKey, '0'); clearCfg();
            // Réinitialiser au mode optimal du probe (pas la config sauvegardée)
            // Note : S.filter conservé intentionnellement (préférence utilisateur, pas lié à la position)
            S.confirmed = ''; S.audioIdx = 0; S.quality = 720; S.burnSub = -1;
            if (probeData) S.step = chooseModeFromProbe(probeData);
            else S.step = 'native';
            // Synchroniser les sélecteurs avec les valeurs réinitialisées
            var qSel = trackBar.querySelector('select[data-track="quality"]');
            if (qSel) qSel.value = S.quality;
            var aSel = trackBar.querySelector('select[data-track="audio"]');
            if (aSel) aSel.value = S.audioIdx;
            updateModeUI();
            onResume(0);
        });
        setTimeout(function() { if (banner.parentNode) { banner.remove(); if (S.dlStop !== null) autoStart(pos); else onResume(pos); } }, 8000);
    }
    if (isVideo) {
        plog('INIT', 'video startup | savedPos=' + savedPos + ' savedCfg=' + JSON.stringify(savedCfg) + ' episodeNav=' + JSON.stringify(episodeNav));
        hint.textContent = 'Analyse...'; hint.className = 'player-hint';
        var streamStarted = false;
        var fallbackAt = 0;
        var probeCtrl  = typeof AbortController !== 'undefined' ? new AbortController() : null;
        var probeTimer = setTimeout(function() { if (probeCtrl) probeCtrl.abort(); }, 12000);
        // Fallback : démarrer en natif si le probe est trop lent
        var fallbackTimer = setTimeout(function() {
            if (!streamStarted) {
                plog('INIT', 'probe timeout → fallback natif');
                streamStarted = true; fallbackAt = Date.now(); hint.textContent = '';
                if (savedPos > 30) { showResumeBanner(savedPos, function(pos) { startStream(pos); }); }
                else { autoStart(savedPos); }
            }
        }, 2000);
        fetch(base + '?' + pp + 'probe=1', probeCtrl ? {signal: probeCtrl.signal} : {})
            .then(function(r) {
                clearTimeout(probeTimer);
                if (!r.ok) throw new Error('probe HTTP ' + r.status);
                return r.json();
            })
            .then(function(d) {
                clearTimeout(fallbackTimer);
                probeData = d;
                plog('PROBE', 'received', {codec: d.videoCodec, h: d.videoHeight, dur: d.duration, isMP4: d.isMP4, isMKV: d.isMKV, audio: (d.audio||[]).length, subs: (d.subtitles||[]).length});
                if (isVideo && !isUHDSource && (d.videoHeight || 0) >= uhdMinHeight) {
                    isUHDSource = true;
                    plog('PROBE', 'source UHD confirmee par la sonde (h=' + d.videoHeight + ')');
                    if (curMode() === 'transcode') warnUHDTranscode();
                }
                if (savedCfg) restoreCfg();
                applyProbe(d);
                if (!streamStarted) {
                    // Probe arrivé à temps → choisir le mode optimal
                    streamStarted = true;
                    if (!savedCfg || !savedCfg.mode) S.step = chooseModeFromProbe(d);
                    if (savedCfg) restoreCfgUI();
                    // Auto-détection HDR : force 'hdr' si colorTransfer indique HDR (écrase localStorage)
                    if (d.colorTransfer && ['smpte2084', 'arib-std-b67', 'smpte428'].indexOf(d.colorTransfer) !== -1) {
                        S.filter = 'hdr';
                        // Mettre à jour le sélecteur UI
                        var filterSel = trackBar.querySelector('select[data-track="filter"]');
                        if (filterSel) filterSel.value = 'hdr';
                        plog('HDR', 'auto-detected colorTransfer=' + d.colorTransfer + ', forcing filter=hdr');
                    }
                    hint.textContent = '';
                    if (savedPos > 30) {
                        plog('INIT', 'show resume banner at ' + fmtTime(savedPos));
                        showResumeBanner(savedPos, function(pos) { plog('RESUME', pos > 0 ? 'reprendre à ' + fmtTime(pos) : 'depuis le début'); startStream(pos); });
                    } else {
                        autoStart(0);
                    }
                } else if (fallbackAt && Date.now() - fallbackAt < 3000) {
                    // Probe arrivé peu après le fallback natif — si le mode optimal est différent, restart proactif
                    // Seulement si < 3s (au-delà, la lecture native est probablement établie)
                    var optimalMode = chooseModeFromProbe(d);
                    if (S.dlStop !== null) S.step = S.confirmed = optimalMode; // stopped by Télécharger: for the next ▶
                    else if (optimalMode !== 'native') {
                        plog('INIT', 'late probe restart → ' + optimalMode + ' at ' + realTime().toFixed(1));
                        S.step = S.confirmed = optimalMode;
                        hint.textContent = optimalMode === 'transcode' ? 'Transcodage en cours...' : 'Remux en cours...';
                        hint.className = 'player-hint transcoding';
                        startStream(playPos());
                    }
                }
                // Si stream déjà démarré (fallback), applyProbe a juste mis à jour l'UI
            })
            .catch(function() {
                clearTimeout(probeTimer); clearTimeout(fallbackTimer);
                if (!streamStarted) {
                    streamStarted = true; hint.textContent = '';
                    if (savedPos > 30) { showResumeBanner(savedPos, function(pos) { startStream(pos); }); }
                    else { autoStart(savedPos); }
                }
            });
    } else {
        player.addEventListener('error', function() {
            hint.textContent = 'Format audio non support\u00e9 par votre navigateur. Utilisez T\u00e9l\u00e9charger.';
            hint.className = 'player-hint error';
        });
        startStream(0);
    }

    // ── Cleanup pour SPA / destroy ──────────────────────────────────────────
    window.__destroyPlayer = function() {
        if (_ac) _ac.abort();
        clearInterval(S.positionSaveInterval);
        clearInterval(S.autoNextTimer);
        clearStallWatchdog();
        clearTimeout(S.videoWidthTimer);
        clearTimeout(stableTimer);
        clearTimeout(S.fsHideTimer);
        seekCo.cancel();
        clearTimeout(S.failRetryTimer);
        ++Subs._gen;   // a pending subtitle wait / answer must not fire after the player is gone
        if (Subs._ro) Subs._ro.disconnect();
        if (Subs._trackUrl) { URL.revokeObjectURL(Subs._trackUrl); Subs._trackUrl = null; }
        player.pause();
        player.removeAttribute('src');
        player.load();
    };
})();
