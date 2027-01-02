"""Mode « Ma chanson » : la chanson fournie remplace la voix, et ses paroles deviennent les sous-titres karaoké.
Les mots sont écoutés avec Whisper, puis recalés sur les paroles écrites (l'écran affiche toujours le texte de Hicham)."""
import difflib, re, subprocess, unicodedata

AUDIO_EXT = (".mp3", ".wav", ".m4a", ".aac", ".ogg", ".flac")

def trouver(job):
    d = job / "audio"
    return next((f for f in sorted(d.iterdir()) if f.suffix.lower() in AUDIO_EXT), None) if d.exists() else None

def lignes(texte):
    """Paroles sans les indications de scène : [Refrain], (couplet), emojis seuls."""
    out = []
    for l in (texte or "").splitlines():
        l = re.sub(r"\[[^\]]*\]", " ", l)
        l = re.sub(r"\s+", " ", l).strip()
        if re.search(r"\w", l): out.append(l)
    return out

def norm(w):
    w = unicodedata.normalize("NFKD", w.lower())
    return "".join(c for c in w if c.isalnum() and not unicodedata.combining(c))

def duree(path):
    r = subprocess.run(["ffprobe", "-v", "error", "-show_entries", "format=duration", "-of", "csv=p=0", str(path)], capture_output=True, text=True)
    return float(r.stdout.strip())

def preparer(src, dest, debut=0.0, longueur=0.0, cola=0.0):
    """Copie l'extrait voulu en WAV stéréo, prolongé de `cola` s dans la chanson (générique de fin : la musique
    continue et descend en douceur au lieu de laisser des secondes muettes). Renvoie (début, durée des paroles
    SANS la cola : c'est cette durée-là qui sert au minutage des sous-titres et du rythme)."""
    total = duree(src)
    debut = debut if 0 <= debut < total - 3 else 0.0
    base = min(longueur, total - debut) if longueur else total - debut
    dur = min(base + max(cola, 0.0), total - debut)
    f = ["loudnorm=I=-14:TP=-1.5"]
    if debut > 0: f.append("afade=t=in:d=0.25")
    if debut + dur < total - 0.5: f.append(f"afade=t=out:st={max(dur - 2.2, 0):.2f}:d=2.2")
    subprocess.run(["ffmpeg", "-y", "-loglevel", "error", "-ss", f"{debut:.3f}", "-i", str(src), "-t", f"{dur:.3f}", "-map", "0:a:0",
                    "-af", ",".join(f), "-ar", "44100", "-ac", "2", str(dest)], check=True)
    return debut, base

def _audio16k(src):
    """Son décodé par ffmpeg (mono 16 kHz) : on ne dépend plus de PyAV, dont une mise à jour a cassé faster-whisper."""
    import numpy as np
    r = subprocess.run(["ffmpeg", "-loglevel", "error", "-i", str(src), "-map", "0:a:0", "-ac", "1", "-ar", "16000", "-f", "f32le", "-"],
                       capture_output=True, check=True)
    return np.frombuffer(r.stdout, dtype=np.float32).copy()

def ecouter(src, log):
    """[(début, fin, mot)] sur la chanson entière, ou [] si Whisper n'est pas disponible."""
    try:
        from faster_whisper import WhisperModel
        m = WhisperModel("small", device="cpu", compute_type="int8")
        segs, _ = m.transcribe(_audio16k(src), word_timestamps=True, multilingual=True, condition_on_previous_text=False, beam_size=5)
        mots = [(w.start, w.end, w.word.strip()) for s in segs for w in (s.words or []) if norm(w.word)]
        log("Écoute de la chanson:", len(mots), "mots entendus")
        return mots
    except Exception as e:
        log("Écoute de la chanson impossible, minutage estimé:", e)
        return []

def _pareils(a, b):
    return a == b or (min(len(a), len(b)) > 3 and difflib.SequenceMatcher(None, a, b).ratio() >= 0.72)

def reperes(par, ent):
    """Alignement global paroles/mots entendus (Needleman-Wunsch) → {indice parole: indice entendu}."""
    n, m = len(par), len(ent)
    gap, S = -0.4, [[0.0] * (m + 1) for _ in range(n + 1)]
    for i in range(1, n + 1): S[i][0] = i * gap
    for j in range(1, m + 1): S[0][j] = j * gap
    eq = {}
    for i in range(1, n + 1):
        for j in range(1, m + 1):
            k = (par[i - 1], ent[j - 1])
            if k not in eq: eq[k] = (1.0 + min(len(k[0]), 8) * 0.1) if _pareils(*k) else -1.0
            S[i][j] = max(S[i - 1][j - 1] + eq[k], S[i - 1][j] + gap, S[i][j - 1] + gap)
    i, j, res = n, m, {}
    while i and j:
        s = eq[(par[i - 1], ent[j - 1])]
        if abs(S[i][j] - (S[i - 1][j - 1] + s)) < 1e-9:
            if s > 0: res[i - 1] = j - 1
            i -= 1; j -= 1
        elif abs(S[i][j] - (S[i - 1][j] + gap)) < 1e-9: i -= 1
        else: j -= 1
    return res

def _repartir(mots, a, b):
    tot = sum(len(w) + 1 for w in mots) or 1; t, out = a, []
    for w in mots:
        d = (b - a) * (len(w) + 1) / tot; out.append((t, t + d)); t += d
    return out

def minuter(lgs, entendus, total):
    """→ [[(début, fin, mot)…] par ligne] sur la chanson entière."""
    plats = [(li, w) for li, l in enumerate(lgs) for w in l.split()]
    mots = [w for _, w in plats]
    rep = reperes([norm(w) for w in mots], [norm(e[2]) for e in entendus]) if mots and entendus else {}
    if len(rep) < max(4, 0.2 * len(mots)):
        a = entendus[0][0] if entendus else min(1.0, total * 0.02)
        b = entendus[-1][1] if entendus else total * 0.97
        temps = _repartir(mots, a, max(b, a + 1))
    else:
        temps = [None] * len(mots)
        for i, j in rep.items(): temps[i] = (entendus[j][0], max(entendus[j][1], entendus[j][0] + 0.08))
        cles = sorted(rep)
        for x, y in zip(cles, cles[1:]):
            if y - x > 1:
                a, b = temps[x][1], max(temps[y][0], temps[x][1])
                besoin = sum(len(w) + 1 for w in mots[x + 1:y]) * 0.11
                if b - a > besoin + 2.0:  # passage instrumental : la fin de la ligne suit x, le reste attend la reprise du chant
                    c = next((k for k in range(x + 1, y) if plats[k][0] != plats[x][0]), y)
                    g, d = mots[x + 1:c], mots[c:y]
                    lg = sum(len(w) + 1 for w in g) * 0.11; ld = sum(len(w) + 1 for w in d) * 0.11
                    tts = _repartir(g, a, a + lg) + _repartir(d, b - ld, b)
                else: tts = _repartir(mots[x + 1:y], a, b)
                for k, tt in zip(range(x + 1, y), tts): temps[k] = tt
        PAR_CAR = 0.075  # débit de rap moyen : sert aux mots avant le premier et après le dernier repère
        t = temps[cles[0]][0]
        for k in range(cles[0] - 1, -1, -1):
            d = (len(mots[k]) + 1) * PAR_CAR; temps[k] = (max(t - d, 0), max(t, 0)); t -= d
        t = temps[cles[-1]][1]
        for k in range(cles[-1] + 1, len(mots)):
            d = (len(mots[k]) + 1) * PAR_CAR; temps[k] = (min(t, total), min(t + d, total)); t += d
    out = [[] for _ in lgs]
    for (li, w), (a, b) in zip(plats, temps): out[li].append((a, b, w))
    return out, len(rep), len(mots)

def segments(src, paroles, debut, dur, log):
    """Même format que la voix : [{text, start, end, words}], limité à l'extrait."""
    ent = ecouter(src, log); lgs = lignes(paroles)
    if lgs:
        par_ligne, ok, tot = minuter(lgs, ent, duree(src))
        log("Paroles recalées:", ok, "mots repérés sur", tot)
    else:  # sans paroles écrites : on affiche ce qui est entendu
        par_ligne, cur = [], []
        for w in ent:
            if cur and (w[0] - cur[-1][1] > 0.6 or len(cur) >= 9): par_ligne.append(cur); cur = []
            cur.append(w)
        if cur: par_ligne.append(cur)
    segs = []
    for l in par_ligne:
        ws = [(max(a - debut, 0), min(b - debut, dur), w) for a, b, w in l if b - a > 0.005 and b > debut + 0.05 and a < debut + dur - 0.15]
        if ws: segs.append({"text": " ".join(w[2] for w in ws), "start": ws[0][0], "end": ws[-1][1], "words": ws})
    return segs

# ------------------------------------------------------------------ rythme (cuts à l'image, extrait centré sur le refrain)

def energie(src, hop=0.5):
    """Enveloppe d'énergie (RMS, 0..1) de la chanson entière, un point toutes les `hop` secondes."""
    import numpy as np
    r = subprocess.run(["ffmpeg", "-loglevel", "error", "-i", str(src), "-map", "0:a:0", "-ac", "1", "-ar", "8000", "-f", "f32le", "-"],
                       capture_output=True, check=True)
    a = np.frombuffer(r.stdout, dtype=np.float32)
    n = int(8000 * hop) or 1
    nb = max(1, len(a) // n)
    a = a[: nb * n].reshape(nb, n)
    rms = np.sqrt(np.mean(a * a, axis=1))
    if rms.max() > 1e-6: rms = rms / rms.max()
    # lissage léger (médiane mobile) pour ignorer les pics très courts (consonnes, percussions isolées)
    if nb >= 5:
        pad = np.pad(rms, (2, 2), mode="edge")
        rms = np.array([np.median(pad[i:i + 5]) for i in range(nb)])
    return rms, hop

def estribillo_debut(src, longueur, hop=0.5):
    """Renvoie le début (s) de la fenêtre de `longueur` s la plus énergique (approximation du refrain)."""
    rms, h = energie(src, hop)
    total = len(rms) * h
    w = max(1, int(longueur / h))
    if w >= len(rms): return 0.0
    # moyenne glissante par fenêtre via somme cumulée
    import numpy as np
    cs = np.concatenate(([0.0], np.cumsum(rms)))
    sums = cs[w:] - cs[:-w]
    marge = max(1, int(3.0 / h))  # on évite les 3 dernières secondes pour ne pas déborder
    if len(sums) > 2 * marge:
        sums = sums[marge:-marge] if marge < len(sums) else sums
        best = marge + int(np.argmax(sums))
    else:
        best = int(np.argmax(sums))
    debut = best * h
    return max(0.0, min(debut, max(0.0, total - longueur)))

def golpes(src, hop=0.05, sensibilite=0.5):
    """Temps forts (attaques sonores), en secondes : sert à caler une coupe pile sur un battement de la musique."""
    import numpy as np
    rms, h = energie(src, hop=hop)
    flux = np.diff(rms, prepend=rms[0])
    flux = np.clip(flux, 0, None)
    if flux.max() > 1e-9: flux = flux / flux.max()
    seuil = max(0.08, float(np.mean(flux) + sensibilite * np.std(flux)))
    min_ecart = max(1, int(0.15 / h))  # pas deux temps forts à moins de 150 ms (tempo très rapide inclus)
    pics, last = [], -min_ecart
    for i in range(1, len(flux) - 1):
        if flux[i] >= seuil and flux[i] >= flux[i - 1] and flux[i] >= flux[i + 1] and i - last >= min_ecart:
            pics.append(i * h); last = i
    return pics

def plan_rythme(total, src, plancher=1.5, plafond=4.0, contraste=0.75):
    """[(début, fin), ...] qui couvrent `total` s (durée de `src`, l'extrait déjà préparé) : plans de `plancher` à
    `plafond` s, plus courts sur les passages énergiques (refrain), chaque coupure calée sur le temps fort le plus
    proche de la musique."""
    import numpy as np
    moy_cible = (plancher + plafond) / 2.2
    n0 = max(4, round(total / moy_cible))
    try:
        rms, hop = energie(src)
        if len(rms) < 4: raise ValueError("extrait trop court pour une analyse de rythme")
        cs = np.concatenate(([0.0], np.cumsum(rms)))
        bornes_idx = np.linspace(0, len(rms), n0 + 1)
        cs_idx = np.arange(len(cs))
        niveaux = np.array([
            (np.interp(bornes_idx[i + 1], cs_idx, cs) - np.interp(bornes_idx[i], cs_idx, cs)) / max(bornes_idx[i + 1] - bornes_idx[i], 1e-6)
            for i in range(n0)
        ])
    except Exception:
        niveaux = np.full(n0, 0.5)
    poids = 1.0 / (0.35 + niveaux); poids = poids / poids.mean()
    moy = total / n0
    durs = np.clip(moy * (1 + contraste * (poids - 1)), plancher, plafond)
    for _ in range(8):
        ecart = total - durs.sum()
        if abs(ecart) < 0.01: break
        libres = (durs > plancher + 0.01) if ecart < 0 else (durs < plafond - 0.01)
        if not libres.any(): break
        durs[libres] += ecart * (durs[libres] / durs[libres].sum())
        durs = np.clip(durs, plancher, plafond)
    bounds = [0.0]
    for d in durs: bounds.append(bounds[-1] + float(d))
    try:
        pics = np.array(golpes(src))
    except Exception:
        pics = np.array([])
    if len(pics):
        fenetre = min(0.6, (plafond - plancher) / 2)
        for i in range(1, len(bounds) - 1):
            candidats = pics[(pics >= bounds[i] - fenetre) & (pics <= bounds[i] + fenetre)]
            if len(candidats):
                cible = float(candidats[np.argmin(np.abs(candidats - bounds[i]))])
                if cible - bounds[i - 1] >= plancher * 0.8 and bounds[i + 1] - cible >= plancher * 0.8:
                    bounds[i] = cible
    for i in range(1, len(bounds)):  # toujours strictement croissant après calage
        if bounds[i] <= bounds[i - 1]: bounds[i] = bounds[i - 1] + 0.05
    if bounds[-1] != total and bounds[-1] > 0:  # on force la somme exacte (réajustement proportionnel imperceptible)
        echelle = total / bounds[-1]
        bounds = [b * echelle for b in bounds]
    return [(bounds[i], bounds[i + 1]) for i in range(len(bounds) - 1)]

def repartir_rythme(n, total, src, contraste=0.65, plancher=1.0):
    """Durées (s) de `n` plans qui couvrent `total` s : plus courtes sur les passages énergiques, plus longues sur les calmes.
    Les bornes sont relatives à la durée moyenne par plan (pas des secondes fixes) : toujours faisable, quelle que soit
    la longueur de la chanson ou le nombre de plans."""
    import numpy as np
    if n <= 1: return [total]
    moy = total / n
    try:
        rms, hop = energie(src)
        if len(rms) < 4: raise ValueError("chanson trop courte pour une analyse de rythme")
        # énergie moyenne sur chaque tranche de durée égale (pas un seul point : plus fiable sur une voix/chant)
        cs = np.concatenate(([0.0], np.cumsum(rms)))
        bornes = np.linspace(0, len(rms), n + 1)  # positions fractionnaires dans le tableau d'énergie (indices, pas secondes)
        cs_idx = np.arange(len(cs))
        niveaux = np.array([
            (np.interp(bornes[i + 1], cs_idx, cs) - np.interp(bornes[i], cs_idx, cs)) / max(bornes[i + 1] - bornes[i], 1e-6)
            for i in range(n)
        ])
    except Exception:
        niveaux = np.full(n, 0.5)
    poids = 1.0 / (0.35 + niveaux)  # calme (niveau bas) -> poids fort -> plan plus long ; énergique -> plan plus court
    poids = poids / poids.mean()  # poids moyen = 1 : le contraste s'applique autour de la durée moyenne, jamais loin d'elle
    durs = moy * (1 + contraste * (poids - 1))
    mini, maxi = max(plancher, moy * 0.3), moy * 2.4
    durs = np.clip(durs, mini, maxi)
    # deuxième passe : on redistribue l'écart pour revenir exactement à `total` (toujours possible : moy est strictement entre mini et maxi)
    for _ in range(8):
        ecart = total - durs.sum()
        if abs(ecart) < 0.01: break
        libres = (durs > mini + 0.01) if ecart < 0 else (durs < maxi - 0.01)
        if not libres.any(): break
        durs[libres] += ecart * (durs[libres] / durs[libres].sum())
        durs = np.clip(durs, mini, maxi)
    return [float(d) for d in durs]
