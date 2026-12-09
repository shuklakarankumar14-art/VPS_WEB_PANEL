# Kya kya fix / add hua (v2)

## Mile hue ERRORS (purane code me)
1. ADMIN_PASSWORD / ADMIN_USERNAME variable na ho to na admin account banta tha, na panel login hota tha -> "password wala page khulta hi nahi".
2. Bot ka webhook apne aap set nahi hota tha (panel me haath se karna padta tha) -> bot me kuch notification nahi aata tha.
3. Bot sirf Key banata tha; bheji hui file website se judti hi nahi thi.
4. Dockerfile me `zip` extension nahi tha -> website ZIP upload par `Class ZipArchive not found` (500 error).
5. Download/site links `http://` ban rahe the (Railway proxy ke piche https detect nahi hota tha) -> link khulte nahi the.
6. Device limit IP+browser se gina jata tha -> mobile data me IP badalte hi "device limit poori" aa jata tha. Ab cookie se pehchan.
7. IP spoof: `X-Forwarded-For` ka pehla value liya ja raha tha -> rate-limit bypass ho sakta tha.
8. SECURITY: /uploads me .php file direct chal sakti thi, aur view_site.php uploaded PHP execute karta tha (RCE). Ab block.
9. Hosted website ke andar ke relative links (css/js/img) tut jate the. Ab `/view_site.php/<user>/<site>/` URL.
10. website.php: khali site name se poori user directory delete ho sakti thi.
11. share.php: kisi ki bhi file id share ho sakti thi (IDOR).
12. Sessions /tmp me thi -> har redeploy par sab logout. Ab /data/sessions.
13. SQLite "database is locked" se bachne ke liye busy-timeout + WAL.
14. Login par brute-force limit nahi thi; koi logging nahi thi.
15. `error_log=/dev/stderr` (www-data permission issue) hata diya; errors Apache log -> Railway Logs.

## Naya
- Hardcoded settings: `keygate.php` ke upar (KG_BOT_TOKEN, KG_OWNER_ID, KG_ADMIN_PASS, KG_ADMIN_USER). Env variable ho to wo bhi chalta hai.
- Admin Master Key / Password = `KG_ADMIN_PASS`: Key box me daalo ya neeche ★ ko 2 baar tap -> Admin Password -> seedha admin.php (FileShare admin auto-login).
- Bot: auto webhook, boot notification, /start menu, Website Link, 1-Click Key, Files, Logs, `/ping`.
- Bot ko file/APK/video/audio/photo bhejo (<=20MB) -> website par judkar link. ZIP/HTML + caption `site naam` -> hosted website.
- Notifications: Key use, naya order, naya user, admin login, galat admin password (3+ baar).
- Logging: file `/data/logs/app.log` + DB + Railway Logs; global PHP error/fatal logger; Panel -> Logs (filter, download, clear); Bot `/logs`.
- admin.php: user add form, Key Panel link, action logs.
