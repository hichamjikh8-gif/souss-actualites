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
        base_list = MAROC_FR if _maroc(titre + " " + base) else NEUTRES_FR
        scenes = [{"requete": base_list[i % len(base_list)], "perso": False} for i in range(n)]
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
