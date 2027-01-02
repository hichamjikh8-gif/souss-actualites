"""Mode « Ma chanson » : recherche et téléchargement de vrais clips vidéo (Pexels) pour illustrer le thème de la chanson.

Règle de presse : jamais un clip d'archive présenté comme une personne ou un fait réel précis. Les requêtes envoyées à
Claude puis à Pexels ne portent que sur des lieux, ambiances ou objets (jamais un nom de personne réelle ni un
événement daté) ; si rien de clair ne ressort, on retombe sur des paysages/ambiances neutres élégants.
La clé PEXELS_API_KEY est lue depuis l'environnement (secret GitHub Actions) ; jamais écrite ni affichée ici.
"""
import json, os, re, subprocess, unicodedata
from pathlib import Path
import requests

PEXELS_KEY = os.environ.get("PEXELS_API_KEY")
UA = {"User-Agent": "SoussActualitesStudio/1.0 (contact: souss-actualites.com)"}

NEUTRES_FR = ["calm ocean waves golden light", "clouds timelapse golden sunset", "mountain road driving view",
              "city lights traffic night", "walking path in nature", "hands holding warm coffee cup",
              "rain drops on window", "crowd celebration flags waving", "starry night sky timelapse",
              "busy city street evening"]
MAROC_FR = ["Agadir beach sunrise morocco", "Atlas mountains berber village", "moroccan souk market busy",
            "Marrakech street palm trees", "morocco coastline cliffs ocean", "moroccan medina narrow alleys",
            "moroccan mint tea pouring", "morocco flag crowd celebration", "sahara desert dunes morocco",
            "Essaouira fishing boats port"]

# ------------------------------------------------------------------ guion gratuit (sans IA payante)
# Lieux précis (marocains ou non) cités dans le titre/paroles -> requête Pexels en anglais. Vérifié en premier,
# avant le dictionnaire de thèmes, pour que « Agadir » batte « mer » si les deux sont présents.
LIEUX = {
    "agadir": "Agadir beach sunrise morocco", "أكادير": "Agadir beach sunrise morocco",
    "souss": "Souss valley morocco landscape", "سوس": "Souss valley morocco landscape",
    "taghazout": "Taghazout surf morocco beach", "تغازوت": "Taghazout surf morocco beach",
    "essaouira": "Essaouira fishing boats port", "الصويرة": "Essaouira fishing boats port",
    "marrakech": "Marrakech street palm trees", "مراكش": "Marrakech street palm trees",
    "casablanca": "Casablanca city morocco skyline", "الدار البيضاء": "Casablanca city morocco skyline",
    "rabat": "Rabat morocco kasbah ocean", "الرباط": "Rabat morocco kasbah ocean",
    "fès": "Fez medina morocco alleys", "fes": "Fez medina morocco alleys", "فاس": "Fez medina morocco alleys",
    "tanger": "Tangier morocco coastline", "طنجة": "Tangier morocco coastline",
    "atlas": "Atlas mountains berber village", "الأطلس": "Atlas mountains berber village",
    "sahara": "sahara desert dunes morocco", "الصحراء": "sahara desert dunes morocco",
    "tiznit": "Tiznit morocco old walls", "تيزنيت": "Tiznit morocco old walls",
    "taroudant": "Taroudant morocco city walls", "تارودانت": "Taroudant morocco city walls",
    "inezgane": "morocco souk market busy", "إنزكان": "morocco souk market busy",
    "ouarzazate": "Ouarzazate morocco kasbah desert", "ورزازات": "Ouarzazate morocco kasbah desert",
    "dakhla": "Dakhla lagoon morocco beach", "الداخلة": "Dakhla lagoon morocco beach",
    "paris": "Paris city eiffel tower", "مدريد": "Madrid city spain street", "madrid": "Madrid city spain street",
    "barcelone": "Barcelona city spain street", "barcelona": "Barcelona city spain street",
}

# Mots-clés de paroles (français / arabe / espagnol) -> requête Pexels en anglais. Comparaison mot entier
# (jamais un morceau d'un autre mot) : marche pour les trois langues, y compris les dérivés (aimer/aimée, حب/أحب...).
KEYWORDS = [
    (("amour", "aimer", "aimée", "aime", "حب", "أحب", "حبيب", "amor", "querer"), "romantic golden sunset silhouette couple"),
    (("coeur", "cœur", "قلب", "corazon", "corazón"), "heart hands golden light closeup"),
    (("mer", "océan", "ocean", "بحر", "mar", "vague", "vagues", "موج", "ola", "olas"), "ocean waves aerial view"),
    (("plage", "شاطئ", "playa"), "beach sunset waves slow motion"),
    (("montagne", "montagnes", "جبل", "جبال", "montaña", "montañas"), "mountain landscape drone aerial"),
    (("désert", "صحراء", "desierto"), "desert dunes golden sand drone"),
    (("ville", "مدينة", "ciudad"), "city skyline night lights timelapse"),
    (("nuit", "ليل", "noche"), "starry night sky timelapse"),
    (("soleil", "شمس", "sol"), "golden sunset sky clouds timelapse"),
    (("ciel", "nuage", "nuages", "سماء", "غيوم", "cielo", "nube", "nubes"), "clouds timelapse sky blue"),
    (("danse", "danser", "رقص", "baile", "bailar"), "people dancing celebration joyful"),
    (("route", "chemin", "طريق", "camino"), "road trip driving sunset view"),
    (("famille", "عائلة", "familia"), "family walking together beach sunset"),
    (("liberté", "حرية", "libertad", "libre"), "bird flying freedom sky"),
    (("larme", "larmes", "pleurer", "دمعة", "دموع", "lagrima", "lágrima"), "rain window emotional slow"),
    (("sourire", "rire", "ابتسامة", "ضحك", "sonrisa", "reir", "reír"), "happy people laughing outdoor"),
    (("rêve", "rêver", "حلم", "sueño", "soñar"), "dreamy clouds sky timelapse soft"),
    (("voyage", "partir", "سفر", "viaje", "viajar"), "airplane window travel view clouds"),
    (("feu", "نار", "fuego"), "campfire flames night closeup"),
    (("pluie", "مطر", "lluvia"), "rain falling window drops"),
    (("vent", "ريح", "viento"), "wind blowing trees field"),
    (("rivière", "fleuve", "eau", "نهر", "ماء", "rio", "río", "agua"), "river water flowing nature"),
    (("jardin", "fleur", "fleurs", "حديقة", "زهرة", "flor", "flores"), "flowers garden blooming close up"),
    (("enfant", "enfants", "طفل", "أطفال", "niño", "niños"), "children playing outdoor joyful"),
    (("mère", "maman", "أم", "والدة", "madre", "mama"), "mother hugging child warm light"),
    (("père", "papa", "أب", "والد", "padre"), "father and child walking outdoor"),
    (("souk", "marché", "سوق", "mercado"), "moroccan souk market busy colorful"),
    (("thé", "الشاي", "النعناع"), "moroccan mint tea pouring"),  # pas "té"/"te" espagnol : trop proche du pronom "te" (te quiero)
    (("village", "قرية", "pueblo"), "berber village morocco mountains"),
    (("étoile", "étoiles", "نجمة", "نجوم", "estrella", "estrellas"), "starry night sky milky way"),
    (("musique", "chanson", "موسيقى", "أغنية", "musica", "música", "cancion", "canción"), "concert crowd lights music"),
    (("drapeau", "علم", "bandera"), "flag waving crowd celebration"),
    (("retour", "revenir", "عودة", "vuelta", "volver"), "homecoming walking path sunset"),
    (("attendre", "attente", "انتظار", "espera", "esperar"), "person waiting window looking out"),
    (("espoir", "أمل", "esperanza"), "sunrise horizon hope golden light"),
    (("travail", "travailler", "عمل", "trabajo", "trabajar"), "working hands sunset silhouette"),
    (("argent", "مال", "dinero"), "city business district skyline"),
    (("paix", "سلام", "paz"), "peaceful nature calm landscape"),
]

def _norm_txt(s):
    s = unicodedata.normalize("NFKD", (s or "").lower())
    return "".join(c for c in s if not unicodedata.combining(c))

AR_RE = re.compile(r"[؀-ۿ]")
# Préfixes arabes courants collés au mot (article « ال », et/avec/par/pour-que « و ب ل ف ») : on les essaie en
# plus du mot tel quel (jamais à sa place), sinon une racine qui commence par une de ces lettres (ex: "بحر", mer)
# serait amputée à tort.
AR_PREFIXES = ("بال", "كال", "وال", "فال", "لل", "ال", "و", "ب", "ل", "ف")

def _ar_candidats(w):
    """Le mot tel quel, + ses formes après avoir retiré un préfixe (1 ou 2, empilés) : le dictionnaire n'a que
    des racines, donc on ne tranche jamais laquelle est « la bonne » — on vérifie juste si l'une d'elles y est."""
    cands = {w}
    s = w
    for _ in range(2):
        trouve = False
        for p in AR_PREFIXES:
            if s.startswith(p) and len(s) - len(p) >= 2:
                s = s[len(p):]; cands.add(s); trouve = True; break
        if not trouve: break
    return cands

def _candidats(mot):
    """Formes candidates d'un mot du texte, à comparer aux clés (déjà en forme de base) du dictionnaire."""
    return _ar_candidats(mot) if AR_RE.search(mot) else {_norm_txt(mot)}

def _tokeniser(texte):
    """-> [(candidats, position)] : un mot entier par élément (jamais un morceau de mot)."""
    out = []
    for m in re.finditer(r"\w+", texte, re.UNICODE):
        out.append((_candidats(m.group(0)), m.start()))
    return out

def _guion_gratuit(titre, paroles, article, n, log):
    """Sans IA (gratuit) : mots-clés entiers du titre/paroles/article (FR/AR/ES) -> requêtes Pexels en anglais,
    dans l'ordre d'apparition. Les scènes générales ne servent qu'en dernier recours, si rien n'a été trouvé."""
    texte = " ".join([titre or "", paroles or "", article or ""])
    tokens = _tokeniser(texte)
    trouves = []
    # 1) lieux précis, dans l'ordre d'apparition dans le texte (mot entier, jamais un morceau d'un autre mot)
    positions = []
    for mot, req in LIEUX.items():
        cle = mot if AR_RE.search(mot) else _norm_txt(mot)
        pos = next((p for cands, p in tokens if cle in cands), None)
        if pos is not None: positions.append((pos, req))
    # 2) thèmes de paroles, dans l'ordre d'apparition
    for mots, req in KEYWORDS:
        for mot in mots:
            cle = mot if AR_RE.search(mot) else _norm_txt(mot)
            pos = next((p for cands, p in tokens if cle in cands), None)
            if pos is not None: positions.append((pos, req)); break
    positions.sort(key=lambda x: x[0])
    vus = set()
    for _, req in positions:
        if req not in vus: trouves.append(req); vus.add(req)
    log("Thème gratuit (sans IA) détecté :", len(trouves), "requêtes —", trouves[:6])
    if not trouves:
        trouves = MAROC_FR if _maroc(texte) else NEUTRES_FR
    # on répète les requêtes trouvées (avec une légère variation d'angle) pour couvrir toute la chanson,
    # plutôt que de retomber sur des scènes neutres dès qu'on a fait le tour des thèmes identifiés
    variantes = ["", " close up", " wide shot", " slow motion", " aerial view"]
    scenes = []
    for i in range(n):
        base = trouves[i % len(trouves)]
        v = variantes[(i // len(trouves)) % len(variantes)] if len(trouves) < n else ""
        scenes.append({"requete": (base + v).strip(), "perso": False})
    return scenes

def _slug(s):
    s = unicodedata.normalize("NFKD", s.lower()).encode("ascii", "ignore").decode()
    return re.sub(r"[^a-z0-9]+", "_", s).strip("_")[:40] or "clip"

def _claude(prompt, max_tokens=1100):
    key = os.environ.get("ANTHROPIC_API_KEY")
    if not key: return None
    try:
        r = requests.post("https://api.anthropic.com/v1/messages", timeout=60, headers={
            "x-api-key": key, "anthropic-version": "2023-06-01", "content-type": "application/json"},
            json={"model": os.environ.get("CLAUDE_MODEL", "claude-sonnet-5-5"), "max_tokens": max_tokens,
                  "messages": [{"role": "user", "content": prompt}]})
        return r.json()["content"][0]["text"]
    except Exception:
        return None

def _maroc(texte):
    return bool(re.search(r"maroc|morocc|agadir|souss|atlas|sahara|casablanca|marrakech|رباط|مغرب|مغربي|أكادير|سوس",
                           texte.lower()))

def guion(titre, paroles, article, duree, ar, log):
    """-> [{"requete": "3-6 mots anglais, lieu/ambiance seulement", "perso": bool}] : le plan de tournage de la chanson."""
    n = max(4, min(26, round(duree / 7.0)))
    base = (paroles or "").strip()[:3000] or (article or "").strip()[:1500]
    prompt = (
        "Tu prépares le plan de tournage (storyboard) d'un clip vidéo vertical pour une chanson. Réponds UNIQUEMENT avec "
        f"un tableau JSON, sans aucun texte autour, de {n} scènes dans l'ordre de la chanson. Chaque scène est un objet :\n"
        '{"requete": "3 à 6 mots EN ANGLAIS décrivant uniquement un lieu, une ambiance, un objet ou un paysage filmable en '
        "vidéo libre de droits — jamais le nom d'une personne réelle (artiste, politicien...), jamais un événement précis "
        'et daté : décris l\'ambiance ou le décor évoqué, pas le fait lui-même", '
        '"perso": true si ce moment du clip devrait plutôt montrer une photo/vidéo personnelle de l\'auteur si disponible '
        "(portrait, lieu précis de sa vie), false si une image libre de droits convient très bien}\n\n"
        "Si le thème évoque le Maroc ou une ville/région marocaine précise, les requêtes doivent évoquer des lieux ou "
        "ambiances marocains réels et variés (plage, médina, Atlas, désert, souk, drapeau, thé à la menthe...). Sinon, "
        "utilise des paysages ou ambiances neutres et élégants (mer, ciel, ville la nuit, nature), jamais une scène "
        "absurde ou hors sujet.\n\n"
        f"TITRE : {titre}\n\nPAROLES OU TEXTE DE RÉFÉRENCE :\n{base}"
    )
    txt = _claude(prompt)
    scenes = []
    if txt:
        try:
            m = re.search(r"\[.*\]", txt, re.S)
            data = json.loads(m.group(0) if m else txt)
            for it in data:
                q = (it.get("requete") or it.get("query") or "").strip()
                if q: scenes.append({"requete": q, "perso": bool(it.get("perso"))})
        except Exception as e:
            log("Guion IA illisible, repli neutre :", e)
    if not scenes:
        scenes = _guion_gratuit(titre, paroles, article, n, log)
    log("Guion de scènes (chanson) :", len(scenes), "scènes —", [s["requete"] for s in scenes[:4]])
    return scenes[:n] if len(scenes) > n else scenes

def _buscar(query, per_page=6, orientation="portrait"):
    if not PEXELS_KEY: return []
    try:
        r = requests.get("https://api.pexels.com/videos/search", headers=dict(Authorization=PEXELS_KEY, **UA),
                          timeout=30, params={"query": query, "per_page": per_page, "orientation": orientation})
        if not r.ok: return []
        return r.json().get("videos", [])
    except Exception:
        return []

def _mejor_archivo(video, minh=960):
    fs = [f for f in (video.get("video_files") or []) if f.get("height") and f.get("width")]
    verticales = [f for f in fs if f["height"] >= f["width"]]
    pool = verticales or fs
    altos = [f for f in pool if f["height"] >= minh]
    pool = altos or pool
    pool.sort(key=lambda f: -f["height"])
    return pool[0] if pool else None

def _descargar(url, dest, minimo_s):
    try:
        r = requests.get(url, headers=UA, timeout=90, stream=True)
        if not r.ok: return False
        with open(dest, "wb") as fh:
            for chunk in r.iter_content(1 << 16):
                if chunk: fh.write(chunk)
        out = subprocess.run(["ffprobe", "-v", "error", "-show_entries", "format=duration", "-of", "csv=p=0", str(dest)],
                              capture_output=True, text=True).stdout.strip()
        return bool(out) and float(out) >= minimo_s - 0.3
    except Exception:
        return False

def clips_para_cancion(out_dir, titre, paroles, article, duree, ar, log):
    """-> [(Path, credit, perso_ici)] dans l'ordre du clip : vrais clips Pexels téléchargés et prêts à monter."""
    if not PEXELS_KEY:
        log("PEXELS_API_KEY absente : pas de clips automatiques pour cette chanson.")
        return []
    scenes = guion(titre, paroles, article, duree, ar, log)
    vdir = Path(out_dir) / "clips"; vdir.mkdir(exist_ok=True)
    usados, resultado = set(), []
    for i, sc in enumerate(scenes):
        q = sc["requete"]
        vids = _buscar(q) or _buscar("morocco landscape nature" if _maroc(q) else "calm landscape nature ambiance")
        elegido = None
        for v in vids:
            if v.get("id") in usados: continue
            f = _mejor_archivo(v)
            if f: elegido = (v, f); break
        if not elegido and vids:
            f = _mejor_archivo(vids[0])
            if f: elegido = (vids[0], f)
        if not elegido:
            log("Pexels : rien trouvé pour «", q, "»"); continue
        v, f = elegido
        dest = vdir / f"{i:02d}_{_slug(q)}.mp4"
        minimo = min(6.0, max(2.0, duree / max(len(scenes), 1) * 0.6))
        if _descargar(f["link"], dest, minimo):
            usados.add(v.get("id"))
            autor = (v.get("user") or {}).get("name") or "Pexels"
            resultado.append((dest, "Pexels — " + autor, bool(sc.get("perso"))))
        else:
            log("Pexels : téléchargement refusé pour «", q, "»")
    log("Clips Pexels obtenus :", len(resultado), "/", len(scenes))
    return resultado
