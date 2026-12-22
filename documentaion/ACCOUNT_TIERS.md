# ACCOUNT_TIERS.md — Kontotyper: Regular och Pro

Statusdokument för införandet av ett gratis **Regular**-konto på manjo.me. Målet
är att en besökare ska kunna registrera ett eget konto utan voucherkod, få en
temporär adress, och senare kunna uppgradera till Pro.

Dokumentet är specifikationen som issue-nedbrytningen utgår ifrån. Ändras
designen ska den ändras här först.

## 1. Bakgrund och grundprincip

Sedan adresskapandet låstes bakom inloggning skickas varje besökare som klickar
"Get Email Address" (`index.php`) till `pro_login.php`. Där finns ingen väg in
utan en voucherkod — tjänsten har i praktiken ingen registrering alls.

**Grundprincipen**: kontot är strypmekanismen. Adresser skapas bara av
registrerade konton, och kontotypen avgör vad kontot får göra. Ett gratiskonto är
inte en gäst utan ett riktigt konto som kan uppgraderas.

**Kärnproblemet är inte registreringssidan.** Koden har idag ingen kontotyp:

- `pro_users` + `pro_expires_at` är hela modellen, och `pro_expires_at IS NULL`
  tolkas som livstids-Pro (`pro_auth.php`, `request_login_link`).
- All feature-gating är i praktiken `isset($_SESSION['pro_user_id'])` — dvs
  **inloggad == Pro**. Personliga adresser, webhooks, digests, RSS, client agent
  och TTL 1–7 dagar kontrollerar bara att någon är inloggad, aldrig vad kontot
  är berättigat till.

Släpps fria konton på utan entitlement får varje gratisanvändare allt som
jämförelsetabellen på förstasidan listar som Pro-only. Därför är ordningen
**entitlement först, registrering sen**.

**Ingår**
- Kontotyp i datamodellen och en delad entitlement-hjälpare.
- Gating av alla Pro-funktioner mot den hjälparen.
- Självbetjäningsregistrering av Regular-konton med e-postverifiering.
- Pro-registrering som fortsatt kräver voucherkod.
- Degradering av utgångna Pro-konton till Regular i stället för radering.
- Inaktivitetsstädning av gratiskonton.

**Ingår inte**
- Betallösning för publik Pro-registrering. Förbereds med en flagga
  (`PRO_SELF_SIGNUP_ENABLED`, default av) men aktiveras inte.
- Captcha. Bot-skyddet är e-postverifiering, IP-rate limiting och
  domänblockering.
- Anonymt adresskapande. Det är redan avstängt och återinförs inte.
- Byte av tabellnamnet `pro_users` eller sessionsnyckeln
  `$_SESSION['pro_user_id']`. Båda rymmer nu även Regular-konton; namnen behålls
  för att undvika en mekanisk ändring på ett fyrtiotal anropsställen.

### 1.1 Konsekvenser av avgränsningen

Två följder är avsiktliga och ska inte "fixas" utan att designen ändras här
först:

1. **En Regular-användare får färre adresser än en anonym besökare fick.** Precis
   som en inloggad användare idag ersätts den gamla temporära adressen när en ny
   genereras. Det är ett medvetet val: kontot är strypmekanismen.
2. **`pro_users` innehåller icke-Pro-användare.** Tabellnamnet ljuger. Samma sak
   gäller `pro_user_id` i `temp_emails` och sessionen. Läs dem som "konto".

## 2. Datamodell

Fyra kolumner läggs till på `pro_users`. Projektet har ingen
migrationsprocess — schemaändringar görs antingen lazy med `SHOW COLUMNS` före
`ALTER TABLE` (se `pro_profile.php`, `password_changed_at`) eller med
`CREATE TABLE IF NOT EXISTS` (se `magic_link_requests` i `pro_auth.php`). Här
används i stället ett engångsskript, `migrate_account_types.php`, eftersom
befintliga rader måste backfillas och det inte hör hemma i en webbrequest.

| Fält | Typ | Beskrivning |
|---|---|---|
| `account_type` | ENUM('regular','pro') NOT NULL DEFAULT 'regular' | Kontotyp. Befintliga rader backfillas till `'pro'` |
| `email_verified_at` | DATETIME NULL | Sätts när verifieringslänken används. Befintliga rader backfillas till `NOW()` |
| `last_login_at` | DATETIME NULL | Uppdateras vid varje lyckad inloggning. Underlag för inaktivitetsstädning |
| `inactivity_warned_at` | DATETIME NULL | Sätts när varningsmail om inaktivitet skickats |

`pro_expires_at` behåller sin betydelse: `NULL` = ingen bortre gräns,
ett framtida datum = aktiv till dess, ett passerat datum = utgången.

### 2.1 Entitlement-regeln

En användare är Pro när:

```
account_type = 'pro' AND (pro_expires_at IS NULL OR pro_expires_at > NOW())
```

Regeln implementeras **en gång**, i `proUserIsPro(int $userId): bool` i
`config.php`, med per-request static cache. Ingen annan kod får upprepa villkoret.

**Legacy-fallback**: saknas kolumnen `account_type` (migrationen inte körd än)
faller `proUserIsPro()` tillbaka på dagens logik — `pro_expires_at IS NULL` eller
framtida datum räknas som Pro. Det gör att koden kan driftsättas före
migrationen utan att någon degraderas.

### 2.2 Var Pro-status skrivs

Dessa ställen måste sätta `account_type = 'pro'` när de beviljar Pro, annars blir
kontot Regular trots betald eller inlöst Pro:

- `pro_auth.php` — voucher-inlösen, både uppdaterings- och nyskapandegrenen.
- `paddle_webhook.php` (logiken i `paddle_sync.php`) — Paddle Billing. Sätter
  `account_type = 'pro'` och `pro_expires_at` = slutet på betald period
  (prenumeration) eller `NULL` (lifetime). Skapar aldrig konton: en betalning
  som inte kan kopplas till en befintlig rad (via `custom_data.pro_user_id`
  eller kundens e-post) sparas okopplad. Betald tid läggs ovanpå
  den Pro-tid kontot redan hade (trial, voucher): återstående tid vid
  övertagandet sparas som bonus och `pro_expires_at` = betald period + bonus.
  Förnyelser lägger inte till bonusen igen, och den förbrukas när den betalda
  tiden har upphört.

## 3. Entitlement-matris

"Inloggad" betyder att `$_SESSION['pro_user_id']` är satt. "Pro" betyder att
`proUserIsPro()` returnerar true.

| Funktion | Utloggad | Regular | Pro |
|---|---|---|---|
| Skapa temporär adress | ✗ | ✓ (en aktiv åt gången) | ✓ (en aktiv åt gången) |
| Adressens livslängd | — | 24 h | 1–7 dygn, valbart |
| Lagringskvot för mottagen mejl | 10 MB (per anonym adress) | 10 MB | 100 MB |
| Läsa inkorg via delad länk | ✓ | ✓ | ✓ |
| Skapa personlig adress | ✗ | ✗ | ✓ (max 10) |
| Lista/radera egna personliga adresser | ✗ | ✓ | ✓ |
| Webhooks | ✗ | ✗ | ✓ |
| Digest-mail | ✗ | ✗ | ✓ |
| RSS-feed | ✗ | ✗ | ✓ |
| Client agent | ✗ | ✗ | ✓ |
| Rotera signeringsnycklar | ✗ | ✗ | ✓ |
| Lösenord, 2FA, profilinställningar | ✗ | ✓ | ✓ |

**Notera raden "Lista/radera egna personliga adresser".** Den är öppen för
Regular med flit: ett degraderat konto måste kunna se och ta bort sina adresser
under grace-perioden (avsnitt 6.1). Endast *skapandet* kräver Pro.

**Notera raden "Lagringskvot för mottagen mejl".** Den är per konto (alla
kontots adresser) och, för en adress utan konto, per adress. Nivån avgörs av
`proUserIsPro()`, som en provperiod räknas som Pro i; gränsen läses om vid
varje mejl i `MailboxQuota` (#340), så ett konto som tappar Pro trimmas till
10 MB av nästa mejl (äldst först) och ett som uppgraderar slutar trimmas.
Mejl avvisas aldrig för att kvoten är full, och ingen underrättas. Se
`documentaion/EMAIL_STORAGE_ARCHITECTURE.md` §3.1 och avsnitt 6.1 nedan.

**Notera raden "RSS-feed".** Den täcker båda slagen av flöde: kontots flöde
(`pro_users.feed_token`, alla adresser) och per-adress-flödena
(`temp_emails.feed_token`, ett per personlig adress, #160). Båda är Pro-only och
serveras av samma endpoint. Raden "Lista/radera egna personliga adresser" visar
bara en boolean `feed_enabled`, aldrig själva token — därför kan ett degraderat
konto se och radera adresser utan att komma åt en giltig flödes-URL.

Enhetligt felsvar från gatade JSON-endpoints:

```php
['success' => false, 'error' => 'Pro required', 'pro_required' => true]
```

## 4. Registrering

Ny sida `register.php` med två lägen, styrda av `?plan=regular|pro`. Båda postar
till samma endpoint, `register_account` i `pro_auth.php`.

### 4.1 Flöde

1. Besökaren fyller i e-post, lösenord och lösenordsbekräftelse. I pro-läget
   dessutom en voucherkod.
2. Endpointet validerar, rate limit-kontrollerar och skapar en rad i `pro_users`
   med `email_verified_at = NULL`, `address_ttl_days = 1` och `password_hash =
   NULL`. Hashen av det angivna lösenordet sparas bara knuten till länken som
   skickas (`pending_profile_changes`, `login_tokens.php`).
3. I pro-läget löses voucherkoden in i samma flöde via
   `redeemVoucherForEmail()`. Går inlösen inte igenom skapas inget Pro-konto.
4. Ett verifieringsmail skickas med en engångstoken (samma `login_tokens`-tabell
   och samma tokenformat som magic link).
5. Länken går till `pro_login.php?token=…`. Att öppna den ändrar inget: sidan
   visar en knapp, och token förbrukas först när knappen postas (samma sak för
   bekräfta- och ångra-länkarna i `pro_auth.php`). Är kontot overifierat och har ett
   lösenord att bekräfta, ber sidan om det innan token förbrukas: rätt lösenord
   gör det till kontots lösenord, "fortsätt utan lösenord" lämnar kontot utan.
   I samma steg sätts `email_verified_at = NOW()` och användaren loggas in.

Det gäller även rader från tidigare med lösenordet redan i `pro_users`. Ett
lösenord börjar alltså bara gälla när den som öppnat länken har skrivit det.

### 4.2 Anti-missbruk

Öppen gratisregistrering på en tempmail-tjänst är en magnet för kontofarmning.
Voucherkravet är det som skyddar idag; när det faller bort krävs:

- **E-postverifiering.** Ett overifierat konto kan inte logga in på något sätt.
- **IP-rate limiting** i tabellen `registration_requests`, byggd exakt som
  `magic_link_requests` i `pro_auth.php` (fönsterräkning, fail-open vid DB-fel,
  `flagMaliciousActivity()` vid överskridande).
- **Egen domän blockeras.** Samma kontroll som redan finns i `getOrCreateProUser()`
  och i voucher-inlösen: e-post på `EMAIL_DOMAIN` avvisas.
- **Blocklista för kända engångsdomäner**, i `config.php`. Ironiskt men
  nödvändigt — annars går farmningen via en annan tempmail-tjänst.
- **`detectSuspiciousPatterns()`** på inputen, som på övriga POST-actions.

### 4.3 Befintlig e-postadress

Svaret till klienten är alltid detsamma, oavsett utfall — annars blir endpointet
en kontoenumerator.

| Läge | Åtgärd |
|---|---|
| Ingen rad finns | Skapa konto, skicka verifieringsmail |
| Verifierat konto finns | Skapa inget. Skicka ett "du har redan ett konto"-mail med länk till inloggning |
| Overifierat konto, yngre än 24 h | Skicka en ny verifieringslänk, knuten till det lösenord som angavs nu. Skapa inget nytt |
| Overifierat konto, äldre än 24 h | Skriv över raden med de nya uppgifterna och skicka nytt verifieringsmail |

Sista raden är skyddet mot e-postsquatting: utan den kan vem som helst
registrera någon annans adress och permanent blockera den riktiga ägaren.

## 5. Inloggning

Inloggningen blir **tiernutral**. Gatingen sitter på funktionerna, inte på
dörren. Det tar också bort en befintlig inkonsekvens: magic link kontrollerar
idag Pro-status innan länk skickas, medan lösenordsinloggning inte kontrollerar
något alls.

| Väg | Krav efter ändringen |
|---|---|
| Magic link (`request_login_link`) | Kontot finns och `email_verified_at IS NOT NULL` |
| Lösenord (`password_login`) | Samma, plus korrekt lösenord och ev. 2FA |
| Verifieringslänk (`pro_login.php?token=`) | Giltig, oanvänd token |

Svaret från `request_login_link` förblir generiskt (`['success' => true]`) i
samtliga fall, inklusive okänt och overifierat konto.

`last_login_at` sätts i alla tre vägarna — magic link i `pro_login.php`,
lösenordsinloggning efter lyckad verifiering, och `verify_2fa` när utmaningen
klarats.

## 6. Livscykel

### 6.1 Utgången Pro → degradering, inte radering

`cleanupExpiredProUsers()` i `cron/cleanup.php` raderar idag kontot helt efter
sju dagars grace. Med en Regular-nivå är rätt beteende att degradera:

1. Pro-åtkomsten upphör vid `pro_expires_at` (`proUserIsPro()`). Tre dagar
   senare (`PRO_DOWNGRADE_MARGIN_DAYS`, så att en förnyelse som behandlas sent
   lämnar inställningarna kvar): sätt `account_type = 'regular'`,
   `digest_enabled = 0`, `address_ttl_days = 1`, `feed_token = NULL`, och
   pausa eller ta bort webhooks. Även kontots per-adress-flöden (#160) nollas
   i samma steg: `temp_emails.feed_token = NULL` för användarens personliga
   adresser, så gamla flödes-URL:er slutar fungera. Antalet nollade rader
   loggas som `address_feed_tokens_cleared`.
2. **`password_hash` nollställs inte längre.** Dagens kod gör det, vilket skulle
   låsa ut en Regular-användare från lösenordsinloggning.
3. **Kontot raderas aldrig.**
4. Personliga adresser behålls till `pro_expires_at + 7 dagar` och raderas
   därefter tillsammans med sina DirectAdmin-forwarders. Dagens sjudagarsgrace
   flyttas alltså från kontot till adresserna.
5. **Lagringskvoten följer med ned.** Ingen separat städning behövs: gränsen
   läses om vid varje mejl, så ett konto som ligger över 10 MB trimmas (äldst
   först, högst `MAX_DELETIONS_PER_RUN` = 500 rader per anrop) av nästa mejl
   som kommer in. Ingen varning, ingen notis — och kontots minne av
   nedgraderingen finns kvar i `account_type`, inte i någon kvotkolumn.

Rutinen ska vara idempotent: en redan degraderad användare behandlas inte om vid
varje körning.

### 6.2 Inaktiva gratiskonton

Utan städning växer `pro_users` obegränsat, och lagringsminimeringen blir svår
att försvara. `cleanupInactiveRegularAccounts()` i `cron/cleanup.php`:

- Underlag: det senaste av `COALESCE(last_login_at, created_at)` och
  `pro_expires_at` (tid med Pro räknas inte).
- Vid 11 månader utan inloggning: varningsmail, `inactivity_warned_at` sätts
  endast när `mail()` tagit emot brevet.
- Vid 12 månader: kontot raderas med sina adresser och forwarders, men bara om
  varningen är minst `REGULAR_INACTIVITY_DAYS - REGULAR_INACTIVITY_WARN_DAYS`
  dagar gammal. Ett konto som redan passerat gränsen varnas först. En varning
  från före senaste inloggningen eller Pro-slutet räknas inte.
- Ett konto med en Paddle-prenumeration som inte är `canceled` raderas aldrig.
  Saknas en kolumn eller Paddle-tabellen raderas ingenting.
- Konton med `account_type = 'pro'` rörs aldrig, oavsett inaktivitet.

Trösklarna är konfigurerbara via `REGULAR_INACTIVITY_DAYS` och
`REGULAR_INACTIVITY_WARN_DAYS`.

## 7. Ingångar i gränssnittet

- `index.php`: knappen "Get Email Address" pekar för utloggade på
  `register.php`, med text som skiljer "skapa konto" från "logga in".
- Under jämförelsetabellen Pro vs Regular: två länkar — "Create a free account"
  (`register.php?plan=regular`) och "Get Pro with a code" (`register.php?plan=pro`).
- Tabellens `Regular`-kolumn beskriver idag den *anonyma* upplevelsen ("Public —
  anyone with the address can read emails"). Efter ändringen betyder Regular ett
  registrerat gratiskonto, och kolumnen skrivs om. Raderna Spam protection och
  Attachments påstår dessutom en skillnad som inte finns i koden; de skrivs om så
  att de är sanna.
- `partials/nav.php`: "Sign up"-länk för utloggade.
- `pro_login.php`: "Getting Started" skrivs om — steg 1 är inte längre "lös in en
  kod".

## 8. Uppgradering och betallösning

Uppgradering från Regular till Pro sker på två sätt, båda för ett inloggat konto:

- **Betalning** på `pricing.php` (Paddle, skarpt sedan 2026-10-05, #280):
  månad, år eller engångsköp. `paddle_webhook.php` → `paddle_sync.php` sätter
  `pro_expires_at` (+ `account_type = 'pro'`), och betald tid läggs ovanpå den
  Pro-tid kontot redan hade (provperiod, voucher). Kassan kräver inloggning, så
  varje betalning bär `custom_data.pro_user_id`; synken skapar aldrig konton.
  Kunden avslutar eller byter kort via "Manage billing" (Paddles kundportal).
  En godkänd full återbetalning eller chargeback (`adjustment.*`, tabellen
  `paddle_adjustments`) drar in det köpet gav: ett livstidsköp faller tillbaka
  till kontots slutdatum före köpet, och en prenumeration slutar vid
  återbetalningen för den period som gällde då. Delåterbetalningar ändrar
  inget, och en `chargeback_reverse` återställer.
- **Voucher**, från profilsidan, via samma `redeemVoucherForEmail()` som
  registreringen använder.

Vouchers skapas av en administratör på `voucher_admin.php` — enstaka koder eller
ett parti om upp till 500 engångskoder, med CSV-export — se
`documentaion/VOUCHERS.md`.

Kravet på voucherkod i `register.php?plan=pro` styrs av en enda flagga,
`PRO_SELF_SIGNUP_ENABLED` (default av), och den är fortfarande av: Pro-valet vid
registrering kräver en kod, och den som saknar kod skapar ett gratiskonto och
betalar inloggad. Flaggan behövs först om kassan öppnas för gäster.

Buy Me a Coffee-integrationen (`bmac_handler.php`) är borttagen: den
anropades aldrig i produktion och webhook-hemligheten var aldrig satt.

Provperioden (avsnitt 10) är påslagen redan nu, oberoende av
`PRO_SELF_SIGNUP_ENABLED` - betallösningen ska finnas på plats innan de första
provperioderna löper ut, inte innan provperioden själv får börja ge Pro.

## 9. Utrullningsordning

Ordningen är säkerhetskritisk i ett avseende: gating utan migration skulle
degradera samtliga användare.

1. Spec + migration (`migrate_account_types.php`). Kör migrationen på servern
   **innan** gating-koden driftsätts. Kod utan migration är säker tack vare
   legacy-fallbacken; migration utan kod är också säker.
2. Entitlement-gating och tiernutral inloggning. Osynligt för nuvarande
   användare — alla är `pro` efter backfillen.
3. Registrering och UI-ingångar. Här blir registreringen publik.
4. Degradering och inaktivitetsstädning.
5. Uppgraderingsvägen, när betallösningen närmar sig.

## 10. Provperiod för Pro (#267)

Varje nytt Regular-konto får **60 dagar Pro** för att hinna vänja sig vid
systemet, men bara **en gång per e-postadress, någonsin**. Att radera kontot
och registrera samma adress igen startar inte om provperioden - de 60 dagarna
räknas alltid från den dag adressen **först** sågs. Ett konto som raderas dag
20 och registreras om dag 30 får därför 30 dagars Pro kvar; registreras det om
dag 70 får det ingen alls.

Under provperioden är kontot Pro även för lagringskvoten: `proUserIsPro()`
svarar true, så det är `MAILBOX_QUOTA_PRO_BYTES` (100 MB) som gäller. När
perioden tar slut går kontot tillbaka till 10 MB, och överskjutande mejl
trimmas äldst först när nästa mejl kommer in (avsnitt 6.1 punkt 5).

Tre vägar registrerar en adress i `pro_trial_claims`, via
`proTrialRecordClaim()` i `pro_trial.php`:

- första verifieringen i `pro_login.php`, när `email_verified_at` går från
  NULL till satt;
- en bekräftad e-postbytesbegäran (`update_email`-flödet i `pro_auth.php`).

**Bara den första av dessa - första verifieringen - beviljar en provperiod**
(`proTrialGrantOnVerification()`). De övriga två registrerar bara adressen, så
att den räknas som sedd utan att ge Pro. En adress registreras aldrig bara för
att ett formulär skickas in - annars skulle vem som helst kunna göra slut på
någon annans provperiod genom att fylla i deras adress.

Det lagrade värdet är aldrig adressen själv utan en engångshash:
`hash_hmac('sha256', normaliserad_adress, PRO_TRIAL_HASH_KEY)`, 64 gemena
hexadecimala tecken. Normaliseringen (`proTrialNormalizeEmail()`) trimmar,
gör om till gemener, delar på **sista** `@`, klipper lokaldelen vid första
`+` och tar bort **alla** punkter ur lokaldelen innan den sätts ihop igen -
samma regel oavsett domän, och resultatet behöver inte vara en levererbar
adress. `PRO_TRIAL_HASH_KEY` måste vara minst 32 tecken och får **aldrig
ändras** efter att den satts: en ny nyckel gör alla lagrade hashar
omatchningsbara, vilket tyst skulle låta samma adresser göra anspråk på en ny
provperiod.

`PRO_TRIAL_DAYS` (default 60) styr längden på provperioden. `0` slår av
provperioden helt, men adresser registreras fortfarande i
`pro_trial_claims` (så att en senare påslagning räknar rätt från början).

En beviljad provperiod är bara `account_type = 'pro'` med `pro_expires_at`
satt till `first_seen_at + PRO_TRIAL_DAYS` - samma fält som allt annat Pro.
Den löper därför ut genom den befintliga degraderingen i §6.1
(`cleanupExpiredProUsers()`); ingen ny utgångskod behövdes.

`pro_trial_claims` (skapad av `migrate_trial_claims.php`) har medvetet
**ingen koppling** till `pro_users` - varken främmande nyckel eller annan
länk - så att raden överlever kontoradering. En claim-rad hålls i **fem år**
efter `first_seen_at` (`$config['trial']['claim_retention_days']`, default
1825) och städas därefter av `cleanupExpiredTrialClaims()` i
`cron/cleanup.php`; efter det räknas adressen som aldrig sedd.

Provperioden är **fail-closed**: en saknad eller för kort
`PRO_TRIAL_HASH_KEY`, en saknad `pro_trial_claims`-tabell eller ett
databasfel registrerar ingen adress och beviljar ingen provperiod, men
blockerar aldrig en inloggning eller verifiering (fail-open på
inloggningen, precis som §5).

Utrullningsordning: kör `migrate_trial_claims.php` och sätt
`PRO_TRIAL_HASH_KEY` **innan** steg 2-koden (första verifieringen beviljar
provperioder) driftsätts. Utan dem loggas ett fel och ingen provperiod
beviljas, men inget annat går sönder.

## 11. Retentionsspärr (retention hold, #369)

Ett Pro-konto kan pausa raderingen av sin egen inkommande post. En **spärr**
(retention hold) förlänger det som annars skulle raderas: medan den är aktiv
behålls posten på kontots **Sticky-adresser** i `days` dagar från det att den
anlände, i stället för kontots vanliga adresslivslängd (`address_ttl_days`,
1–7 dagar). **Tidsatta adresser berörs inte** — de löper ut enligt sitt eget
schema och tar sin post med sig. Lagringskvoten är oförändrad: en spärr flyttar
bara ett meddelandes utgångsdatum framåt, den rör varken kvotens storlek eller
`MailboxQuota`s ordning äldst-först (avsnitt 6.1 punkt 5).

- **Endast Pro.** `EmailStorage::resolveExpiresAt()` läser en aktiv spärr via
  `activeRetentionHoldDays()` bara för en Sticky-adress vars ägare
  `ownerIsPro()` säger är Pro. Ett Regular-konto, en Tidsatt adress, en anonym
  adress, ett konto utan aktiv spärr och ett konto vars Pro löpt ut får exakt
  dagens beteende.
- **Gränser.** En spärr varar `$config['retention_hold']['days']` (default 30,
  `RETENTION_HOLD_DAYS`), och ett konto får starta högst
  `$config['retention_hold']['max_per_year']` (default 4,
  `RETENTION_HOLD_MAX_PER_YEAR`) spärrar i valfritt 365-dagarsfönster. Varje rad
  räknas, även en som avslutades i förtid, och en redan aktiv spärr blockerar en
  ny.
- **Start och slut.** `retentionHoldStart()` i `retention_hold.php` vägrar en
  aktiv spärr eller en förbrukad årsram och förlänger, i samma transaktion, den
  post som annars skulle gå ut inom fönstret till `received_at + days` — men
  aldrig kortare än det datum raden redan har. `retentionHoldEnd()` sätter
  `ended_at` och lämnar de förlängda datumen orörda: det som redan förlängts
  ligger kvar. Kontot väljer spärren i **Default lifetime**-kortet på
  profilsidan.
- **Fail-open på mejlvägen.** En saknad tabell (`migrate_retention_holds.php`
  har inte körts), ett saknat bibliotek eller ett uppslagsfel ger ingen spärr —
  som mest en WARNING med `user_id` — och kan aldrig fördröja eller avvisa ett
  mejl.
- **Vid degradering.** När Pro tar slut (avsnitt 6.1) är ägaren inte längre Pro,
  så `resolveExpiresAt()` slutar lägga på spärren: ny post får en dags
  livslängd direkt, och `address_ttl_days` sätts till 1 av degraderingen. Post som
  redan förlängts behåller sitt datum och följer den ordinarie
  degraderingsvägen — Sticky-adresserna och deras post raderas
  `pro_expires_at + 7 dagar` enligt 6.1 punkt 4.

Tabellen `retention_holds` skapas av `migrate_retention_holds.php` och har
medvetet ingen främmande nyckel till `pro_users` (som `address_cooldowns`), så
en spärr går att räkna även efter att kontot raderats; `check_retention_holds.php`
rapporterar en sådan föräldralös rad i stället för att kaskadradera den.
`tests/retention_hold_test.php` är regressionssviten.

## 12. Värvning (referrals, #387)

Epic: [#387](https://github.com/Manjo-Consulting-AB/tempmail/issues/387).
Varje konto har en personlig inbjudningslänk, `<base_url>/invite/<kod>`. En
vän som skapar ett konto via den och köper **12 månader Pro** inom
`REFERRAL_WINDOW_DAYS` (default 120) dagar får `REFERRAL_BONUS_MONTHS`
(default 3) extra månader — vännens nästa betalning flyttas så många månader
framåt. Den som bjöd in får lika många månader Pro
`REFERRAL_HOLD_DAYS` (default 30) dagar efter vännens betalning, eller
`REFERRAL_STICKY_BONUS` (default 3) fler Sticky-adresser om kontot har
Lifetime. Antalet värvningar är obegränsat och belöningarna staplas. Alla
siffror kommer från `referralSettings($config['referral'] ?? [])` — funktionen
tar `referral`-blocket, aldrig hela `$config` — och aldrig från text i koden.
Programmet är avstängt tills `REFERRAL_ENABLED=1`.

### 12.1 Regler

- **Länken.** Koden är 8 tecken ur alfabetet `23456789abcdefghjkmnpqrstuvwxyz`,
  skapas första gången den behövs (`referralEnsureCode()`) och lagras i
  `pro_users.referral_code` (UNIQUE). Den visar aldrig användarnamn eller
  e-post. Alla kontotyper har en, även Regular.
- **Klicket.** `invite.php` svarar alltid med samma 302 till `/`. Bara när
  programmet är på och koden finns sätts cookien `ms_ref` (`HttpOnly`,
  `SameSite=Lax`, `REFERRAL_COOKIE_DAYS` dagar). Inget skrivs i databasen vid
  ett klick.
- **Bindningen.** Vid registreringen läggs cookiens kod i
  `pro_users.referral_pending_code`, eftersom verifieringslänken ofta öppnas i
  en webbläsare utan cookien. En `referrals`-rad skapas **bara vid kontots
  första verifiering** (`pro_login.php`, samma ögonblick som provperioden i §10)
  och bara om adressen aldrig tidigare setts: `referralAddressIsNew()` läser
  `pro_trial_claims` **innan** `proTrialGrantOnVerification()` registrerar
  claimen. Ett raderat konto som registreras om skapar därför aldrig en
  värvning. Bindningen ändras aldrig, ett befintligt konto kan aldrig bli
  värvat, och `referee_id` är UNIQUE. Ingen rad skapas (INFO-logg) om
  värvaren är samma konto, om adresserna har samma kanoniska form
  (`proTrialNormalizeEmail()`) eller om värvarens konto inte finns.
- **Fönstret.** `window_ends_at = created_at + REFERRAL_WINDOW_DAYS`. Bara
  vännens **första kvalificerande köp** inom fönstret räknas. En `joined`-rad
  vars fönster gått ut blir `expired`.
- **Kvalificerande köp.** En prenumeration på **årspriset** som blir `active`
  (inklusive byte från månad till år inom fönstret), eller ett Lifetime-köp
  (`transaction.completed` på `once`-priset). Ett månadsabonnemang kvalificerar
  inte. Är den betalande Paddle-kunden redan kopplad till värvarens konto
  ogiltigförklaras raden (`void_reason = 'same_customer'`).
- **Vännens belöning**, direkt: årsabonnemangets `next_billed_at` flyttas
  `REFERRAL_BONUS_MONTHS` kalendermånader framåt (31 jan + 1 månad = sista
  februari) genom Paddles API (`PATCH /subscriptions/{id}`,
  `proration_billing_mode: do_not_bill`) — nästa debitering skjuts upp, så
  "betala 12, få 15" stämmer bokstavligt. Saknar prenumerationen
  `next_billed_at` (en uppsägning är schemalagd) läggs månaderna i stället på
  `pro_expires_at`. Ett Lifetime-köp ger vännen inget extra, men värvaren
  belönas ändå. Återstående provdagar följer med som vanligt via
  `bonus_seconds`.
- **Värvarens belöning**, `referrer_reward_due_at = qualified_at +
  REFERRAL_HOLD_DAYS`, och för ett årsköp först när vännens egen belöning är
  klar. Slaget bestäms **när belöningen ges**, ur värvarens tillstånd då:
  `sticky` (`bonus_sticky_slots += REFERRAL_STICKY_BONUS`) **bara för ett
  Pro-konto utan utgångsdatum (Lifetime)**; `billing` (samma uppskjutning av
  `next_billed_at`) om kontot har en `active`/`trialing`-prenumeration utan
  schemalagd ändring; annars `months` (`pro_expires_at = max(nu,
  pro_expires_at) + REFERRAL_BONUS_MONTHS`, `account_type = 'pro'`). Ett
  **Regular-konto utan utgångsdatum** är inte Lifetime och får `months`
  (epikens beslut 7; Sticky-platser vore värdelösa för det). Redan givna
  belöningar konverteras aldrig. Kortet Invite friends på profilsidan visar
  Lifetime-texten efter samma regel.
- **Återbetalning.** En justering som återkallar den kvalificerande betalningen
  (samma regel som `paddle_adjustments.revoked_at`) innan värvaren belönats
  ogiltigförklarar värvningen (`void_reason = 'refunded'`); vännens egen bonus
  försvinner med den återbetalda prenumerationen via den befintliga
  återbetalningshanteringen. **Ingen återtagning efter att värvaren belönats**:
  en senare återbetalning eller chargeback loggar bara en WARNING med
  värvningens id.
- **Sticky-taket.** `stickyLimitFor()` i `config.php` är den enda källan:
  `null` för admin, annars `10 + bonus_sticky_slots`. Bonusplatserna räknas
  bara medan kontot är Pro. Marknadsförings- och juridisk text säger fortsatt
  "up to 10"; bara profilen visar "10 + N bonus".
- **Integritet.** Värvaren ser aldrig mer än antal (`joined`, `pending`,
  `rewarded`, ur `referralSummaryFor()`): ingen väns adress, namn eller datum.
  `referrals` innehåller bara konto-id, utan främmande nycklar (som resten av
  schemat), så `referee_id` blir kvar som ett naket heltal när kontot raderas;
  ingen rensning tar bort `referrals`-rader. Ingen logg innehåller en adress
  eller en kod. Reglerna publiceras i `terms.php`, `refund-policy.php` och
  `privacy.php` (kakan `ms_ref`).
- **Ingen gräns, men bevakning.** Cron loggar en WARNING när en värvare fått mer
  än 5 belöningar på 30 dagar. Det finns inget tak: "obegränsat" är en del av
  löftet och varje belöning kräver en riktig årsbetalning.

### 12.2 Datamodell

`migrate_referrals.php` (idempotent, CLI) lägger till
`pro_users.referral_code` (VARCHAR(16), UNIQUE `uq_pu_referral_code`),
`pro_users.referral_pending_code` och `pro_users.bonus_sticky_slots` (INT,
default 0) samt skapar `referrals`, huvudboken med en rad per värvad
(`UNIQUE referee_id`; index `idx_ref_referrer`, `idx_ref_due`,
`idx_ref_window`). Kolumnerna: `referrer_id`, `referee_id`, `status`,
`created_at`, `window_ends_at`, `plan` (`year`/`lifetime`), `subscription_id`,
`transaction_id`, `qualified_at`, `referee_reward_at`,
`referee_target_billed_at`, `referrer_reward_due_at`, `referrer_reward_kind`
(`billing`/`months`/`sticky`), `referrer_target_billed_at`,
`referrer_reward_at`, `void_reason`, `attempts` och `updated_at`. **Alla
datum i `referrals` är lokal tid** (`Y-m-d H:i:s`); Paddles UTC-tider
omvandlas med `paddleUtcToLocal()` och `paddleRfc3339ToUtc()`. Vouchersystemet
används inte för belöningar. `check_referrals.php` granskar schemat och de
tillstånd som aldrig är legitima.

### 12.3 Statusar

| Status | Betydelse |
|---|---|
| `joined` | Bunden vid första verifieringen, inget köpt än. Blir `expired` när fönstret gått ut. |
| `qualified` | Ett kvalificerande köp är sett. Vännens belöning ges direkt, värvarens vid `referrer_reward_due_at`. |
| `rewarded` | Värvarens belöning given. Slutstatus; ingen återtagning. |
| `void` | Ogiltig. `void_reason`: `same_customer`, `refunded` eller `referrer_deleted` (en `qualified`-rad vars värvare raderats). |
| `expired` | Fönstret gick ut utan köp. |
| `stuck` | Fem misslyckade försök. Provas aldrig om automatiskt; belöningen ges för hand. |

Flödet: klick → cookie `ms_ref` → `referral_pending_code` → bindning vid
första verifieringen mot `pro_trial_claims` → kvalificering i
`paddle_sync.php` (`referralQualify()`, i webhookens egen transaktion, utan
Paddle-anrop) → belöningar i `cron/referrals.php` (`referralRunRewards()`).

### 12.4 Idempotent flytt och `stuck`

Cron flyttar `next_billed_at` så här, för båda sidor: (1) saknas
`*_target_billed_at` på raden hämtas prenumerationen, målet
(`next_billed_at` + `REFERRAL_BONUS_MONTHS`) beräknas och **lagras på raden
före PATCH**; (2) prenumerationen hämtas, och visar den redan målet är flytten
klar; (3) annars PATCH:as målet. Ett PATCH som lyckades i Paddle men vars
DB-skrivning föll tas därför aldrig om. Varje fel räknar upp `attempts` och
loggar en WARNING; vid fem blir raden `stuck` och en ERROR
(`Referral reward stuck, grant by hand`) loggas med `referral_id`, sidan och
`subscription_id`. Ett Paddle-anrop görs aldrig inne i en DB-transaktion, och
en misslyckad belöning blockerar aldrig en webhook.

`paddleSyncSubscription()` ger en `active`/`trialing`-prenumeration åtkomst
till `max(current_billing_period.ends_at, next_billed_at)` (#402). Det ersatte
sandlådekontrollen #393: sajten körs på Paddle production, så kontrollen av om
perioden följer `next_billed_at` kunde inte göras, och koden beror inte längre
på svaret. `period_ends_at` är oförändrad (återbetalningsklämman jämför den med
`period_snapshot`). Det som återstår att verifiera är att Paddle accepterar
PATCH över huvud taget; det faller i `stuck`-vägen och bekräftas vid den första
riktiga belöningen. `check_paddle_reschedule.php` kör bara mot sandbox.

### 12.5 Fail-open och fail-closed

**Fail-closed på belöningar, fail-open på allt annat.** En saknad tabell
(`migrate_referrals.php` har inte körts), ett databasfel eller ett Paddle-fel
ger ingen belöning och loggas, men blockerar aldrig registrering,
inloggning, verifiering, kassa eller en webhook. `referralBindOnVerification()`,
`referralQualify()` och `referralVoidOnRefund()` fångar allt och kastar aldrig;
`referralRunRewards()` kastar aldrig och returnerar räknare. Utan
`REFERRAL_ENABLED=1` sätter invitationsvägen ingen cookie, ingenting binds och
ingen belöning körs; befintliga rader behålls. `stickyLimitFor()` faller
tillbaka på 10 om kolumnen saknas eller uppslaget misslyckas.

### 12.6 Utrullningsordning

1. Kör `migrate_referrals.php` i produktion. Koden i övrigt är säker utan den
   (varje anropare hittar ingen tabell, loggar en WARNING och gör ingenting).
2. Håll `REFERRAL_ENABLED=0` medan stegen driftsätts. `PADDLE_API_KEY` behöver
   då behörigheterna "Subscriptions: read" och "Subscriptions: write".
3. Driftsätt sidorna (profilkortet, prisnoten) och de publicerade reglerna i
   `terms.php`, `refund-policy.php` och `privacy.php`. Programmet får inte slås
   på innan reglerna är publicerade.
4. Driftsättaren lägger in crontab-raden som kör `php cron/referrals.php` var
   15:e minut (den finns avsiktligt inte i repot).
5. Sätt `REFERRAL_ENABLED=1`.
