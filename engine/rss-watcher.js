const Parser = require('rss-parser');
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

const parser = new Parser();

// Configuration via variables d'environnement (definies dans Railway, jamais en dur ici)
const FEED_URL = process.env.RSS_FEED_URL || 'https://souss-actualites.com/feed/';
const TELEGRAM_BOT_TOKEN = process.env.TELEGRAM_BOT_TOKEN;
const TELEGRAM_CHAT_ID = process.env.TELEGRAM_CHAT_ID || '@soussactualites_bot';
const ADMIN_TELEGRAM_ID = process.env.ADMIN_TELEGRAM_ID;
const CHECK_INTERVAL_MS = parseInt(process.env.CHECK_INTERVAL_MS || '300000', 10); // 5 minutes
const FACEBOOK_PAGE_ID = process.env.FACEBOOK_PAGE_ID;
const FACEBOOK_PAGE_ACCESS_TOKEN = process.env.FACEBOOK_PAGE_ACCESS_TOKEN;
// X (Twitter) : le compte configure le 2026-09-23 utilise des cles OAuth 1.0a
// "user context" (4 valeurs), pas un Bearer token OAuth2 - X ne les affiche
// qu'une fois a la creation/regeneration, jamais ensuite.
const X_CONSUMER_KEY = process.env.X_CONSUMER_KEY;
const X_CONSUMER_SECRET = process.env.X_CONSUMER_SECRET;
const X_ACCESS_TOKEN = process.env.X_ACCESS_TOKEN;
const X_ACCESS_TOKEN_SECRET = process.env.X_ACCESS_TOKEN_SECRET;

const SEEN_FILE = path.join(__dirname, 'seen.json');

// Retourne null si le fichier est absent ou illisible : seen.json vit dans le
// conteneur du worker, qui n'a aucun volume Railway, donc il disparait a chaque
// redeploiement. checkFeed() traite ce cas comme un premier lancement pour ne
// pas renvoyer tout le flux (voir plus bas).
function loadSeen() {
    try {
          return new Set(JSON.parse(fs.readFileSync(SEEN_FILE, 'utf8')));
    } catch (err) {
          return null;
    }
}

function saveSeen(seen) {
    const arr = Array.from(seen).slice(-500);
    fs.writeFileSync(SEEN_FILE, JSON.stringify(arr));
}

function extractImage(item) {
    const html = item['content:encoded'] || item.content || '';
    const match = html.match(/<img[^>]+src="([^">]+)"/);
    if (match) return match[1];
    if (item.enclosure && item.enclosure.url) return item.enclosure.url;
    return null;
}

async function sendTelegramMessage(item) {
    const text = `${item.title}\n${item.link}`;
    const imageUrl = extractImage(item);
    const base = `https://api.telegram.org/bot${TELEGRAM_BOT_TOKEN}`;

  const endpoint = imageUrl ? `${base}/sendPhoto` : `${base}/sendMessage`;
    const body = imageUrl
      ? { chat_id: TELEGRAM_CHAT_ID, photo: imageUrl, caption: text }
          : { chat_id: TELEGRAM_CHAT_ID, text };

  const response = await fetch(endpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body)
  });

  const data = await response.json();
    if (!data.ok) {
          throw new Error(`Erreur API Telegram: ${JSON.stringify(data)}`);
    }
}

async function alertAdmin(text) {
    if (!TELEGRAM_BOT_TOKEN || !ADMIN_TELEGRAM_ID) return;
    try {
        await fetch(`https://api.telegram.org/bot${TELEGRAM_BOT_TOKEN}/sendMessage`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ chat_id: ADMIN_TELEGRAM_ID, text }),
        });
    } catch (err) {
        console.error('Echec envoi alerte admin:', err.message);
    }
}

// Publie l'article sur la Page Facebook via l'API Graph.
// Ne fait rien si les variables FACEBOOK_PAGE_ID / FACEBOOK_PAGE_ACCESS_TOKEN sont absentes
// (degradation gracieuse : le worker continue de fonctionner sans Facebook).
// Facebook extrait automatiquement le titre, l'image og:image et la description
// depuis l'URL — pas besoin de les envoyer manuellement.
async function sendFacebookPost(item) {
    if (!FACEBOOK_PAGE_ID || !FACEBOOK_PAGE_ACCESS_TOKEN) return null;

    const url = `https://graph.facebook.com/v20.0/${FACEBOOK_PAGE_ID}/feed`;
    const response = await fetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            message: item.title,
            link: item.link,
            access_token: FACEBOOK_PAGE_ACCESS_TOKEN,
        }),
    });

    const data = await response.json();
    if (data.error) {
        throw new Error(`Erreur API Facebook: ${JSON.stringify(data.error)}`);
    }
    return data.id; // post_id retourne par Facebook
}

// ---------------------------------------------------------------------------
// Instagram (compte pro @soussactualites, associe a la Page Facebook le 2026-12-02)
// L'API Instagram n'accepte pas les liens cliquables ni les PNG/WebP : on publie
// par defaut la photo de l'article en JPEG (servie par le mu-plugin sa-ig-image.php)
// avec une legende "titre + resume + lien dans la bio". Si l'article contient en
// plus une video native WordPress (mp4, pas seulement l'embed Dailymotion - voir
// extractVideoUrl), on publie un Reel avec cette video a la place de la photo.
// Utilise le meme jeton de Page que Facebook (il doit avoir les permissions
// instagram_basic + instagram_content_publish). INSTAGRAM_USER_ID est optionnel :
// sinon il est lu depuis la Page (champ instagram_business_account).
// Ne fait rien si Facebook n'est pas configure (degradation gracieuse).
// ---------------------------------------------------------------------------
const INSTAGRAM_ENABLED = (process.env.INSTAGRAM_ENABLED || '1') !== '0';
const INSTAGRAM_ACCESS_TOKEN = process.env.INSTAGRAM_ACCESS_TOKEN || FACEBOOK_PAGE_ACCESS_TOKEN;
let instagramUserId = process.env.INSTAGRAM_USER_ID || null;
const SITE_ORIGIN = new URL(FEED_URL).origin;

async function getInstagramUserId() {
    if (instagramUserId) return instagramUserId;
    const res = await fetch(`https://graph.facebook.com/v20.0/${FACEBOOK_PAGE_ID}?fields=instagram_business_account&access_token=${encodeURIComponent(INSTAGRAM_ACCESS_TOKEN)}`);
    const data = await res.json();
    if (data.error) throw new Error(`Lecture compte Instagram: ${JSON.stringify(data.error)}`);
    if (!data.instagram_business_account || !data.instagram_business_account.id) {
        throw new Error('Aucun compte Instagram associe a la Page Facebook.');
    }
    instagramUserId = data.instagram_business_account.id;
    return instagramUserId;
}

function stripHtml(s) {
    return String(s || '').replace(/<[^>]*>/g, ' ').replace(/&[a-z#0-9]+;/gi, ' ').replace(/\s+/g, ' ').trim();
}

// Decoupe content:encoded (HTML complet de l'article) en paragraphes texte,
// dans l'ordre d'origine, pour construire un resume long (4-6 paragraphes).
function extractParagraphs(html) {
    const matches = String(html || '').match(/<p[^>]*>([\s\S]*?)<\/p>/gi) || [];
    return matches.map((p) => stripHtml(p)).filter(Boolean);
}

// Resume long pour la legende Instagram : 4 a 6 paragraphes de l'article,
// plafonne a 2000 caracteres au total. Repli sur l'extrait RSS si l'article
// n'a aucun paragraphe <p> exploitable (cas rare).
const SUMMARY_MAX_CHARS = 2000;
const SUMMARY_MAX_PARAGRAPHS = 6;
const SUMMARY_MIN_PARAGRAPHS = 4;

function buildArticleSummary(item) {
    const paragraphs = extractParagraphs(item['content:encoded'] || item.content || '');
    const picked = [];
    let total = 0;
    for (const p of paragraphs) {
        if (picked.length >= SUMMARY_MAX_PARAGRAPHS) break;
        const next = total + (picked.length ? 2 : 0) + p.length;
        if (picked.length >= SUMMARY_MIN_PARAGRAPHS && next > SUMMARY_MAX_CHARS) break;
        picked.push(p);
        total = next;
    }
    let summary = picked.join('\n\n') || stripHtml(item.contentSnippet || item.summary || '');
    if (summary.length > SUMMARY_MAX_CHARS) {
        summary = summary.slice(0, SUMMARY_MAX_CHARS - 1).replace(/\s+\S*$/, '') + '…';
    }
    return summary;
}

function buildInstagramCaption(item) {
    const isArabic = /[؀-ۿ]/.test(item.title || '');
    const summary = buildArticleSummary(item);
    const cta = isArabic ? '📰 المقال كاملاً: الرابط في البايو' : '📰 Article complet : lien dans la bio';
    const tags = isArabic
        ? '#سوس_ماسة #أكادير #المغرب #SoussActualites #SoussMassa #Agadir'
        : '#SoussActualites #SoussMassa #Agadir #Maroc';
    return [item.title, summary, cta, tags].filter(Boolean).join('\n\n').slice(0, 2200);
}

async function graphPost(path, params) {
    const res = await fetch(`https://graph.facebook.com/v20.0/${path}`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ ...params, access_token: INSTAGRAM_ACCESS_TOKEN }),
    });
    const data = await res.json();
    if (data.error) throw new Error(JSON.stringify(data.error));
    return data;
}

// Detecte un fichier video natif WordPress (bloc Video / balise <video>/<source>
// avec un .mp4) dans le contenu de l'article. L'API Dailymotion n'expose aucune
// URL de fichier telechargeable, meme pour le proprietaire du compte (verifie :
// seuls des champs de metadonnees "stream_*" existent, pas de champ "qualities"
// ni "download") - un Reel n'est donc possible que si l'article embarque en plus
// une video native (mp4) uploadee dans la bibliotheque WordPress, pas seulement
// l'iframe d'embed Dailymotion.
function extractVideoUrl(item) {
    const html = item['content:encoded'] || item.content || '';
    const match = html.match(/<(?:video|source)[^>]+src="([^">]+\.mp4[^"]*)"/i);
    return match ? match[1] : null;
}

async function sendInstagramPost(item) {
    if (!INSTAGRAM_ENABLED || !FACEBOOK_PAGE_ID || !INSTAGRAM_ACCESS_TOKEN) return null;
    const igId = await getInstagramUserId();
    const videoUrl = extractVideoUrl(item);
    const caption = buildInstagramCaption(item);

    const container = videoUrl
        ? await graphPost(`${igId}/media`, { media_type: 'REELS', video_url: videoUrl, caption })
        : await graphPost(`${igId}/media`, { image_url: `${SITE_ORIGIN}/?sa_ig_image=${encodeURIComponent(item.link)}`, caption });

    // Instagram traite l'image/la video de facon asynchrone : le traitement d'un
    // Reel est plus long que celui d'une photo, on attend donc nettement plus
    // longtemps avant d'abandonner (jusqu'a ~2 minutes contre ~30s pour une photo).
    const maxAttempts = videoUrl ? 40 : 10;
    for (let i = 0; i < maxAttempts; i++) {
        const st = await fetch(`https://graph.facebook.com/v20.0/${container.id}?fields=status_code&access_token=${encodeURIComponent(INSTAGRAM_ACCESS_TOKEN)}`).then((r) => r.json());
        if (st.status_code === 'FINISHED') break;
        if (st.status_code === 'ERROR') throw new Error(`Traitement ${videoUrl ? 'video' : 'image'} Instagram: ${JSON.stringify(st)}`);
        await new Promise((r) => setTimeout(r, 3000));
    }

    const published = await graphPost(`${igId}/media_publish`, { creation_id: container.id });
    return published.id;
}

// Encodage pourcentage conforme RFC 3986 exige par OAuth 1.0a - encodeURIComponent
// seul laisse passer !*'() non encodes, que la spec OAuth veut encodes.
function oauthPercentEncode(str) {
    return encodeURIComponent(str).replace(/[!*'()]/g, (c) => '%' + c.charCodeAt(0).toString(16).toUpperCase());
}

// Construit l'en-tete Authorization OAuth 1.0a (HMAC-SHA1) pour une requete
// POST sans parametres de requete/formulaire (notre corps est du JSON, donc
// hors signature - seuls les parametres oauth_* entrent dans la base string,
// voir la doc OAuth 1.0a / X : https://developer.x.com/en/docs/authentication/oauth-1-0a/creating-a-signature).
function buildOAuth1Header(method, url) {
    const oauthParams = {
        oauth_consumer_key: X_CONSUMER_KEY,
        oauth_nonce: crypto.randomBytes(16).toString('hex'),
        oauth_signature_method: 'HMAC-SHA1',
        oauth_timestamp: Math.floor(Date.now() / 1000).toString(),
        oauth_token: X_ACCESS_TOKEN,
        oauth_version: '1.0',
    };
    const paramString = Object.keys(oauthParams)
        .sort()
        .map((k) => `${oauthPercentEncode(k)}=${oauthPercentEncode(oauthParams[k])}`)
        .join('&');
    const baseString = [method.toUpperCase(), oauthPercentEncode(url), oauthPercentEncode(paramString)].join('&');
    const signingKey = `${oauthPercentEncode(X_CONSUMER_SECRET)}&${oauthPercentEncode(X_ACCESS_TOKEN_SECRET)}`;
    const signature = crypto.createHmac('sha1', signingKey).update(baseString).digest('base64');

    const headerParams = { ...oauthParams, oauth_signature: signature };
    return 'OAuth ' + Object.keys(headerParams)
        .sort()
        .map((k) => `${oauthPercentEncode(k)}="${oauthPercentEncode(headerParams[k])}"`)
        .join(', ');
}

// Publie l'article sur X (Twitter) via l'API v2 POST /2/tweets, signe en
// OAuth 1.0a "user context" (Consumer Key/Secret + Access Token/Secret) -
// c'est le type de cles que le compte @hiz_hisham a deja generees le
// 2026-08-01 (lecture+ecriture), pas un Bearer token OAuth2. Ne fait rien si
// l'une des 4 valeurs manque (meme degradation gracieuse que Facebook).
async function sendXPost(item) {
    if (!X_CONSUMER_KEY || !X_CONSUMER_SECRET || !X_ACCESS_TOKEN || !X_ACCESS_TOKEN_SECRET) return null;

    // X compte tout lien comme 23 caracteres (raccourci automatique via t.co)
    // quelle que soit sa longueur reelle : on reserve cette place pour le
    // lien + un saut de ligne, et on tronque le titre si besoin.
    const LINK_RESERVED = 23;
    const maxTitleLength = 280 - LINK_RESERVED - 1;
    const title = item.title.length > maxTitleLength
        ? `${item.title.slice(0, maxTitleLength - 1)}…`
        : item.title;
    const text = `${title}\n${item.link}`;

    const url = 'https://api.twitter.com/2/tweets';
    const response = await fetch(url, {
        method: 'POST',
        headers: {
            'Authorization': buildOAuth1Header('POST', url),
            'Content-Type': 'application/json',
        },
        body: JSON.stringify({ text }),
    });

    const data = await response.json();
    if (!response.ok || data.errors) {
        throw new Error(`Erreur API X: ${JSON.stringify(data.errors || data)}`);
    }
    return data.data && data.data.id;
}

async function checkFeed() {
    if (!TELEGRAM_BOT_TOKEN) {
        console.error('TELEGRAM_BOT_TOKEN manquant. Ajoutez cette variable d\'environnement dans Railway.');
        return;
    }

    const storedSeen = loadSeen();
    const isFirstRun = storedSeen === null;
    const seen = storedSeen || new Set();

    try {
        const feed = await parser.parseURL(FEED_URL);
        const newItems = feed.items.filter((item) => item.link && !seen.has(item.link)).reverse();

        // Premier lancement (seen.json absent : conteneur neuf ou redeploiement) :
        // on marque tout le flux comme deja vu sans rien envoyer. Sinon chaque
        // redeploiement repart d'un fichier vide et renvoie les memes articles a
        // Telegram, Facebook et X.
        if (isFirstRun) {
            newItems.forEach((item) => seen.add(item.link));
            saveSeen(seen);
            if (newItems.length > 0) {
                console.log(`Premier lancement (seen.json absent) : ${newItems.length} article(s) du flux marques deja vus, aucun envoi.`);
            }
            return;
        }

        for (const item of newItems) {
            // Telegram
            try {
                await sendTelegramMessage(item);
                console.log(`Telegram OK: ${item.title}`);
            } catch (sendErr) {
                console.error(`Echec Telegram pour "${item.title}":`, sendErr.message);
                await alertAdmin(`⚠️ Échec Telegram pour "${item.title}" : ${sendErr.message}`);
            }

            // Facebook (independant de Telegram — un echec ne bloque pas l'autre)
            try {
                const fbId = await sendFacebookPost(item);
                if (fbId) console.log(`Facebook OK: ${item.title} (post ${fbId})`);
            } catch (fbErr) {
                console.error(`Echec Facebook pour "${item.title}":`, fbErr.message);
                await alertAdmin(`⚠️ Échec Facebook pour "${item.title}" : ${fbErr.message}`);
            }

            // X / Twitter (independant des deux autres)
            try {
                const xId = await sendXPost(item);
                if (xId) console.log(`X OK: ${item.title} (post ${xId})`);
            } catch (xErr) {
                console.error(`Echec X pour "${item.title}":`, xErr.message);
                await alertAdmin(`⚠️ Échec X pour "${item.title}" : ${xErr.message}`);
            }

            // Instagram (independant des autres)
            try {
                const igPostId = await sendInstagramPost(item);
                if (igPostId) console.log(`Instagram OK: ${item.title} (post ${igPostId})`);
            } catch (igErr) {
                console.error(`Echec Instagram pour "${item.title}":`, igErr.message);
                await alertAdmin(`⚠️ Échec Instagram pour "${item.title}" : ${igErr.message}`);
            }

            seen.add(item.link);
        }

        if (newItems.length > 0) {
            saveSeen(seen);
        } else {
            console.log('Aucun nouvel article a envoyer.');
        }
    } catch (err) {
        console.error('Erreur lors de la lecture du flux RSS:', err.message);
    }
}

console.log('Demarrage du worker Souss Actualites (moteur envoi automatique Telegram + Facebook + X + Instagram)');
console.log(`Flux surveille: ${FEED_URL}`);
console.log(`Frequence: toutes les ${CHECK_INTERVAL_MS / 1000} secondes`);

checkFeed();
setInterval(checkFeed, CHECK_INTERVAL_MS);
