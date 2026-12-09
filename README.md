# FileShare Pro + KeyGate (Railway)

Website khulne se pehle **Key** lagti hai (KeyGate). Telegram Bot se Key banti hai, aur Bot ko bheji hui
file seedhe website par judkar download link deti hai.

## Sabse pehle (1 baar)
1. `FileSharePro/keygate.php` ke upar ye 2 line bharo (ya Railway Variables me daalo):
   - `KG_BOT_TOKEN` -> @BotFather wala token (Variable: `BOT_TOKEN`)
   - `KG_OWNER_ID`  -> aapki Telegram ID (Variable: `TG_ADMIN_ID`)
2. Railway -> Settings -> **Networking -> Generate Domain** (public URL ke liye)
3. Railway -> Volumes -> Mount path `/data`  (DB, uploads, logs, sessions yahin bachte hain)
4. Deploy ke baad Bot me `/start` bhejo -> Admin Menu + "Website start ho gayi" notification aayega.
   Webhook **apne aap** set hota hai (panel me haath se kuch nahi karna).

## Admin access
- Admin Password / Master Key: `KG_ADMIN_PASS` (keygate.php ke upar, abhi `ROHIT-X-2010`)
- Website me **neeche ★ par 2 baar tap** -> Admin Password -> seedha Admin Panel (admin.php).
- Ya Key box me wahi Admin Key daalo.
- FileShare admin login: username `admin` (ya `ADMIN_USERNAME`), password wahi Admin Password.
- Admin Panel se: users jodna/hatana, files delete, + "Key Panel" (keys, plans, orders, settings, logs).

## Bot se kya kya
- `/start` -> menu: Key Generate, 1-Click Key, Report, Keys, Users, Admins, Website Link, Files, Logs
- Bot ko koi bhi **file / APK / video / audio / photo** bhejo (max 20MB) -> website par judkar link milta hai.
- ZIP/HTML bhejo aur caption me likho `site mera-naam` -> hosted website ban jaati hai.
- Key use hone par, naye order par, naye user register par, admin login par aapko notification aata hai.

## Logs
- Railway -> Deployments -> View Logs: Apache requests, PHP errors, `[KeyGate]` events.
- Panel -> Logs tab: level/search filter, `app.log` download, clear.
- Bot: `/logs` (sirf owner).

## Optional Variables
`ADMIN_USERNAME`, `ADMIN_PASSWORD`, `ADMIN_EMAIL`, `APP_URL`, `TZ_NAME`. `PORT` mat set karo.
