---
name: operator routing and pricing
overview: "Full refactor playSMS-a u pravi bulk SMS agregator: novi operator-aware routing engine (prioritet + LCR + failover, prefix-bazirano sa hibridnim HLR fallbackom) i rating engine sa cijenama na nivou (korisnik x operater x SMSC), buy/sell split sa margin reportom. Ostajemo na PHP/MySQL stacku, sve ide kroz nove plugine koji se kacuju kroz postojeci sendsms hook sistem, uz migraciju podataka iz `simplerate` i `outgoing`."
todos:
  - id: schema
    content: "DB schema + migracija: napisati `db/playsms-upgrade_1.4.7_to_2.0.sql` sa svim novim tabelama (Operator, OperatorPrefix, HlrCache, BuyRate, SellRate, Route, BillingPro, SmscOperatorStat, FxRate, AuditLog) i indekse"
    status: pending
  - id: operator-plugin
    content: "Plugin `feature/operator/`: fn.php (CRUD operatera i prefiksa), operator_resolve(), longest-prefix matcher, HLR cache, HLR provider interface + 1-2 referent provider implementacija (HLR Lookups, Twilio Lookup)"
    status: pending
  - id: operator-ui
    content: "UI za operator plugin: lista/add/edit/del operatera, CSV import prefiksa, HLR podesavanja po zemlji"
    status: pending
  - id: lcr-plugin
    content: "Plugin `feature/lcr/`: fn_lcr.php sa `lcr_pick_smsc()` (priority, lcr, weighted, quality strategije), failover na DLR, hook `lcr_hook_sendsms_intercept`, anti-loop counter `route_attempts`"
    status: pending
  - id: lcr-ui
    content: "UI za lcr plugin: route list/add/edit (per-user override), quality dashboard (DLR success rate po SMSC x operator), failover audit log"
    status: pending
  - id: billing-pro
    content: "Plugin `feature/billing_pro/`: rate_pro_resolve sa precedence lookup-om (uid x operator x smsc), buy-rate matcher, atomski cansend (FOR UPDATE), zabilljezi buy/sell/margin u tblBillingPro, hook implementacije za sve `billing_*` i `rate_*` core funkcije"
    status: pending
  - id: billing-ui
    content: "UI za billing_pro: buyrate i sellrate listanje/CRUD, effective_from period, multi-currency, margin report (filtrabilan po datum/user/operater/smsc, CSV/JSON export)"
    status: pending
  - id: webservices
    content: "Prosirenja u `web/lib/fn_webservices.php`: op=oresolve, op=quote, op=mreport"
    status: pending
  - id: security
    content: "Sigurnosni patch: prevesti sve nove i kriticne stare upite na prepared statements, ukloniti SQL interpolaciju u simplerate.php i outgoing.php, password_hash migracija sa lazy-upgrade pri loginu"
    status: pending
  - id: perf
    content: "Performance: APCu cache za rate/route resolve, dodatni indexi na `tblBilling`, `tblSMSOutgoing`, `tblDLR`, audit log tabela"
    status: pending
  - id: migration
    content: "Migracioni skripti: legacy `simplerate` -> `tblSellRate`, legacy `outgoing` -> `tblRoute`, seed CSV za poznate operatere (BiH/RS/HR/CG/MK), shadow-test mode (paralelno racunanje 24h)"
    status: pending
  - id: tests
    content: "Test plan: ručni scenariji (per-user override, failover na DLR, LCR vs priority, HLR fallback), SQL provjera margina, regression test postojecih API endpointa"
    status: pending
isProject: false
---

# Plan: Operator-aware Routing + Per-user/Per-SMSC Pricing (full refactor)

## 1. Architektura na visokom nivou

```mermaid
flowchart LR
    sendsms[sendsms_process] --> intercept[sendsms_intercept hook]
    intercept --> opRes[OperatorResolver: prefix DB then HLR fallback]
    opRes --> router[RouteEngine: priority + LCR + failover]
    router --> rater[RateEngine: user x operator x smsc]
    rater --> guard[BalanceGuard: cansend + buy/sell margin check]
    guard --> gw[gateway plugin sendsms]
    gw --> dlr[setsmsdeliverystatus]
    dlr --> billing[Billing: buy_charge sell_charge margin]
```

Tri nova `feature` plugina + dvije nove biblioteke:

- `web/plugin/feature/operator/` — registar operatera, MCCMNC mapa, prefix-range tabela, HLR integracija
- `web/plugin/feature/lcr/` — routing engine, route plans, priority/failover/LCR strategije
- `web/plugin/feature/billing_pro/` — rating engine sa per-user x operator x SMSC, buy/sell, margine
- `web/lib/fn_operator.php` (core API koji zovu drugi plugini)
- `web/lib/fn_lcr.php` (routing core API)

Postojeci `simplerate` i `outgoing` ostaju kao legacy fallback (uključeni/iskljuceni preko plugin managera). Ako su novi plugini aktivni, oni se prvi izvrsavaju u `sendsms_intercept` chainu i postavljaju `smsc` prije nego sto stari plugin to uradi.

## 2. Novi DB schema (DDL)

Sve tabele idu u `db/playsms-upgrade_1.4.7_to_2.0.sql`. Kljucne tabele:

```sql
-- Operateri (jedan za zemlju moze imati N)
CREATE TABLE playsms_tblOperator (
  id INT AUTO_INCREMENT PRIMARY KEY,
  c_timestamp BIGINT NOT NULL DEFAULT 0,
  country_id INT NOT NULL,             -- FK -> playsms_tblCountry.country_id
  operator_code VARCHAR(40) NOT NULL,  -- npr. 'BA_MTEL', 'BA_BHTELECOM'
  operator_name VARCHAR(120) NOT NULL,
  mcc VARCHAR(4) DEFAULT NULL,
  mnc VARCHAR(4) DEFAULT NULL,
  is_active TINYINT NOT NULL DEFAULT 1,
  UNIQUE KEY (operator_code),
  KEY (country_id), KEY (mcc, mnc)
) ENGINE=InnoDB;

-- Prefix ranges -> operator (pokriva i podlistaje brojeva)
CREATE TABLE playsms_tblOperatorPrefix (
  id INT AUTO_INCREMENT PRIMARY KEY,
  c_timestamp BIGINT NOT NULL DEFAULT 0,
  operator_id INT NOT NULL,
  prefix VARCHAR(20) NOT NULL,         -- E.164 bez '+', npr. '38765'
  prefix_len TINYINT NOT NULL,         -- za longest-prefix match
  source ENUM('manual','import','hlr_cache') DEFAULT 'manual',
  KEY (prefix, prefix_len),
  KEY (operator_id)
) ENGINE=InnoDB;

-- HLR cache (po MSISDN-u) sa TTL
CREATE TABLE playsms_tblHlrCache (
  msisdn VARCHAR(20) PRIMARY KEY,
  operator_id INT NOT NULL,
  ported TINYINT NOT NULL DEFAULT 0,
  raw_response TEXT,
  expire_ts BIGINT NOT NULL,
  KEY (expire_ts)
) ENGINE=InnoDB;

-- Buy-price: koliko PLATFORMU kosta SMS preko datog SMSC-a za datog operatera
CREATE TABLE playsms_tblBuyRate (
  id INT AUTO_INCREMENT PRIMARY KEY,
  c_timestamp BIGINT NOT NULL DEFAULT 0,
  smsc_id INT NOT NULL,                -- FK -> playsms_tblGateway.id
  operator_id INT NOT NULL,
  rate DECIMAL(13,5) NOT NULL DEFAULT 0,
  currency VARCHAR(3) NOT NULL DEFAULT 'BAM',
  effective_from BIGINT NOT NULL DEFAULT 0,
  is_active TINYINT NOT NULL DEFAULT 1,
  UNIQUE KEY uniq_buy (smsc_id, operator_id, effective_from)
) ENGINE=InnoDB;

-- Sell-price: cijena za krajnjeg korisnika; per (user x operator x optionally smsc)
CREATE TABLE playsms_tblSellRate (
  id INT AUTO_INCREMENT PRIMARY KEY,
  c_timestamp BIGINT NOT NULL DEFAULT 0,
  uid INT NOT NULL,                    -- 0 = default za sve
  operator_id INT NOT NULL,            -- 0 = default za sve operatere te zemlje (opciono)
  smsc_id INT NOT NULL DEFAULT 0,      -- 0 = vrijedi za sve SMSC-ove
  rate DECIMAL(13,5) NOT NULL DEFAULT 0,
  currency VARCHAR(3) NOT NULL DEFAULT 'BAM',
  effective_from BIGINT NOT NULL DEFAULT 0,
  is_active TINYINT NOT NULL DEFAULT 1,
  UNIQUE KEY uniq_sell (uid, operator_id, smsc_id, effective_from),
  KEY (uid), KEY (operator_id)
) ENGINE=InnoDB;

-- Route plans: koji SMSC za kog operatera + per-user override + strategija
CREATE TABLE playsms_tblRoute (
  id INT AUTO_INCREMENT PRIMARY KEY,
  c_timestamp BIGINT NOT NULL DEFAULT 0,
  uid INT NOT NULL DEFAULT 0,                       -- 0 = global default
  operator_id INT NOT NULL,
  smsc_id INT NOT NULL,
  priority INT NOT NULL DEFAULT 100,                -- manje = visi prioritet
  weight INT NOT NULL DEFAULT 1,                    -- za weighted/round-robin
  strategy ENUM('priority','lcr','weighted','quality') NOT NULL DEFAULT 'priority',
  enable_failover TINYINT NOT NULL DEFAULT 1,
  is_active TINYINT NOT NULL DEFAULT 1,
  KEY (uid, operator_id), KEY (smsc_id)
) ENGINE=InnoDB;

-- Pro Billing log (zamjena/dopuna playsms_tblBilling)
CREATE TABLE playsms_tblBillingPro (
  id INT AUTO_INCREMENT PRIMARY KEY,
  c_timestamp BIGINT NOT NULL,
  smslog_id INT NOT NULL,
  uid INT NOT NULL, parent_uid INT NOT NULL DEFAULT 0,
  smsc_id INT NOT NULL, operator_id INT NOT NULL,
  count INT NOT NULL DEFAULT 1,
  buy_rate DECIMAL(13,5) NOT NULL DEFAULT 0,
  sell_rate DECIMAL(13,5) NOT NULL DEFAULT 0,
  buy_charge DECIMAL(13,5) NOT NULL DEFAULT 0,
  sell_charge DECIMAL(13,5) NOT NULL DEFAULT 0,
  margin DECIMAL(13,5) NOT NULL DEFAULT 0,
  status TINYINT NOT NULL DEFAULT 0,                -- 0 pending, 1 final, 2 refunded
  KEY (smslog_id), KEY (uid), KEY (smsc_id, operator_id), KEY (c_timestamp)
) ENGINE=InnoDB;

-- Quality stats po SMSC x operator (za quality-based LCR i monitoring)
CREATE TABLE playsms_tblSmscOperatorStat (
  smsc_id INT, operator_id INT, window_start BIGINT,
  sent INT, delivered INT, failed INT, latency_ms INT,
  PRIMARY KEY (smsc_id, operator_id, window_start)
) ENGINE=InnoDB;
```

Migracija starih podataka je u `web/plugin/feature/operator/install/migrate_legacy.php`:
- `_featureSimplerate` -> sintetisati operator po `prefix` (prvi match `tblCountry.country_prefix` + ostatak prefiksa) i upisati u `tblSellRate(uid=0, operator_id, smsc_id=0, rate)`
- `_featureOutgoing` -> mapirati `(uid, prefix, smsc)` u `tblRoute(uid, operator_id, smsc_id, priority=100, strategy='priority')`

## 3. Operator Resolver (prefix + HLR hybrid)

Glavni API: `operator_resolve($msisdn, $opts = [])` u [web/lib/fn_operator.php](web/lib/fn_operator.php).

Pseudo-kod:

```php
function operator_resolve($msisdn, $opts = []) {
    $msisdn = core_sanitize_numeric($msisdn);
    // 1) HLR cache
    $cached = operator_hlr_cache_get($msisdn);
    if ($cached && $cached['expire_ts'] > time()) return $cached;
    // 2) longest-prefix match na tblOperatorPrefix (LIMIT 1, ORDER BY prefix_len DESC)
    $byPrefix = operator_match_by_prefix($msisdn);
    if ($byPrefix && !$opts['force_hlr']) return $byPrefix;
    // 3) Hybrid HLR fallback (ako je za zemlju ukljucen i opts dozvoljava)
    if (operator_country_hlr_enabled($byPrefix['country_id']) || $opts['force_hlr']) {
        $hlr = operator_hlr_lookup($msisdn);     // poziv eksternog providera
        if ($hlr) {
            operator_hlr_cache_put($msisdn, $hlr, $opts['ttl'] ?? 86400);
            return $hlr;
        }
    }
    return $byPrefix; // fallback na prefix rezultat (može biti null)
}
```

HLR provideri kao pluginovi: `web/plugin/feature/operator/providers/hlrlookups.php`, `twilio.php`, `messagebird.php` — svaki implementira `provider_hlr_query($msisdn)`. Konfiguracija po zemlji u `tblCountry` (nova kolona `hlr_strategy ENUM('off','optional','required')`).

Longest-prefix match radi jednim upitom: pretrazi sve prefikse koji su prefix od `$msisdn` (PHP gradi liste duzina pa `WHERE prefix IN (...)` ili koristi `LOCATE`), pa `ORDER BY prefix_len DESC LIMIT 1`. Index `(prefix, prefix_len)` to drzi brzim.

## 4. Routing Engine (priority + LCR + failover)

Glavni API: `lcr_pick_smsc($uid, $operator_id, $context)` u [web/lib/fn_lcr.php](web/lib/fn_lcr.php).

Algoritam:

```mermaid
flowchart TD
    A[Pick routes for uid op] --> B{User-specific routes?}
    B -- yes --> C[Use user routes]
    B -- no --> D[Use uid=0 default routes]
    C --> E{Strategy?}
    D --> E
    E -- priority --> F[Sort by priority asc]
    E -- lcr --> G[Join tblBuyRate sort by rate asc]
    E -- weighted --> H[Weighted random]
    E -- quality --> I[Sort by success rate desc]
    F --> J[Try first SMSC]
    G --> J
    H --> J
    I --> J
    J --> K{Send OK or eligible?}
    K -- no and failover --> L[Try next SMSC]
    K -- yes --> M[Bind smslog to smsc]
    L --> J
```

Failover detalji:
- "OK" se mjeri u dvije faze: (a) **submit-time** (gateway plugin vraca FALSE / blocked) — odmah next; (b) **DLR-time** (DLR=2 unutar X sek) — `lcr_failover_resend($smslog_id)` koji pravi novi pokusaj na sledecem SMSC-u i refundira/poveze billing redove.
- Anti-loop: max retry counter u `tblSMSOutgoing` (nova kolona `route_attempts`).

LCR posebno: ucitava `tblBuyRate` za sve kandidate i sortira ascending — bira najjeftiniji **dovoljno kvalitetan** SMSC (filter: `quality > min_quality`).

## 5. Rating Engine (user x operator x smsc)

Glavni API: `rate_pro_resolve($uid, $operator_id, $smsc_id, $sms_count)` u `web/plugin/feature/billing_pro/fn.php`.

Lookup precedence (prvi match pobjedjuje):

1. `(uid=$uid, operator_id=$op, smsc_id=$smsc)` — najspecificnije
2. `(uid=$uid, operator_id=$op, smsc_id=0)` — user override za operatera, bilo koji SMSC
3. `(uid=0, operator_id=$op, smsc_id=$smsc)` — globalno za operatera + SMSC
4. `(uid=0, operator_id=$op, smsc_id=0)` — globalni default za operatera
5. `core_config['main']['default_rate']` — krajnji fallback

Buy-rate: jednostavno `(smsc_id=$smsc, operator_id=$op, is_active=1)` najnoviji `effective_from <= now`.

Hooks:
- `billing_pro_hook_rate_getcharges($uid, $sms_len, $unicode, $sms_to)` — pre-poziva `operator_resolve`, racuna sell_charge, vraca `[count, sell_rate, sell_charge]` (postojeci format kompatibilan sa `rate_getcharges` u [web/lib/fn_rate.php](web/lib/fn_rate.php))
- `billing_pro_hook_rate_cansend(...)` — atomski rezerviše balans (vidi tačku 9 — transakcija)
- `billing_pro_hook_billing_post(...)` — racuna i `buy_charge` i `margin`, upisuje u `tblBillingPro`

## 6. Integracija sa postojecim sendsms tokom

U [web/plugin/core/sendsms/fn.php](web/plugin/core/sendsms/fn.php) ne diramo glavni tok, samo dodajemo nove plugine kao feature hookove:

- `feature/lcr/fn.php::lcr_hook_sendsms_intercept` — radi ono što sad radi `outgoing_hook_sendsms_intercept`, ali kroz operator resolver + route engine. Vraca `$ret['param']['smsc']`.
- `feature/billing_pro/fn.php::billing_pro_hook_*` — implementira sve `billing_*` i `rate_*` core hookove (kao sto sada radi `simplebilling`/`simplerate`).

Aktivacija: u plugin manageru, ako su `lcr` i `billing_pro` aktivni, oni "preuzimaju". Ako su iskljuceni, ostaju stari `outgoing`+`simplerate`+`simplebilling`.

## 7. UI / admin stranice

Nove stranice (slijede playSMS template stil — `tpl_apply()`):

- `index.php?app=main&inc=feature_operator&op=operator_list|add|edit|del|import_csv` — operateri + masovni CSV import prefix-opsega
- `index.php?app=main&inc=feature_operator&op=hlr_settings` — provider, API key, TTL, per-country strategy
- `index.php?app=main&inc=feature_lcr&op=route_list|add|edit` — rute (filteri po user, operater, smsc, strategy)
- `index.php?app=main&inc=feature_billing_pro&op=buyrate_list|sellrate_list` — cjenovnici sa effective_from
- `index.php?app=main&inc=feature_billing_pro&op=margin_report` — P&L izvjestaj (po danu, korisniku, operateru, SMSC-u; export CSV/JSON)
- `index.php?app=main&inc=feature_lcr&op=quality_dashboard` — DLR success rate po SMSC x operator (poslednjih 24h/7d)

## 8. Webservice extenzije

U [web/lib/fn_webservices.php](web/lib/fn_webservices.php) novi endpointi:
- `op=oresolve&msisdn=...` — vraca operator info
- `op=quote&u=...&to=...` — vraca sell_rate prije slanja (korisno za klijente)
- `op=mreport&date_from=&date_to=&group_by=` — margin report za API klijente

## 9. Sigurnost i kvalitet (general improvements)

Ovo se radi paralelno jer su rizicne tacke:

- **SQL injection** — postojeci kod konkatenira parametre (`simplerate.php`, `outgoing.php`, `simplerate_hook_rate_getbyprefix` itd). Sav novi kod ide preko `dba_query($sql, [params])` sa prepared parametrima. Stare tacke u `simplerate.php`/`outgoing.php` se patchuju u istoj rundi (najmanji invariant fix).
- **MD5 password** — `tblUser.password` je MD5 (vidi default admin red u [db/playsms.sql](db/playsms.sql) liniji 1428). Migracija na `password_hash()`/`password_verify()` (bcrypt/argon2) sa lazy upgrade pri loginu. Dodati kolonu `password_algo`.
- **Race condition u billingu** — `simplerate_hook_rate_cansend` provjerava balans i odmah upisuje novi, ali nema transakcije. Pod konkurencijom moze ici u minus. Resenje: `START TRANSACTION; SELECT ... FOR UPDATE; UPDATE ...; COMMIT;` u `billing_pro_hook_rate_cansend`. Tabela `tblUser` mora biti InnoDB (jeste).
- **Indexi** — dodati u `db/playsms-2.0-indexes.sql`: `tblBilling(smslog_id)`, `tblBilling(uid, post_datetime)`, `tblSMSOutgoing(p_status, p_datetime)`, `tblDLR(smslog_id)`. Ovo trenutno nedostaje i ozbiljno usporava bulk slanja.
- **`UNIQUE KEY prefix`** u `featureSimplerate` direktno blokira per-user pricing — uklanja se u migraciji (ili se ostavi jer je legacy, ali se novi rate ide u `tblSellRate`).
- **Audit trail** — nova tabela `tblAuditLog(uid, ts, action, target_type, target_id, before, after)` za promjene cijena, ruta, user balans podesavanja. Bitno za compliance.
- **Caching rate/route** — APCu/in-memory cache (TTL 60s) na vruci `rate_pro_resolve` i `lcr_pick_smsc` jer se zovu pri svakom pojedinacnom SMS-u u broadcastu. Bez ovoga 200k SMS/dan ide u DB pakao.
- **Rate-limit i kvota po korisniku** — nova kolona `tblUser.rate_limit_per_minute` + Redis/DB token bucket.
- **Multi-currency** — `tbl*Rate.currency` + `tblFxRate(from_ccy, to_ccy, rate, valid_from)`; konverzija u user-ovu valutu pri billing-postu.
- **CSRF** — vec postoji `_CSRF_FORM_`, prosiriti i na nove forme.
- **Logging** — strukturirani JSON log (operator_id, smsc_id, decision, reason) u zasebnu rotirajucu datoteku za routing odluke (debug u produkciji).

## 10. Migracija i rollout

1. Backup baze.
2. Apply `db/playsms-upgrade_1.4.7_to_2.0.sql` (schema + indexi).
3. Pokrenuti `web/plugin/feature/operator/install/seed_operators.php` — ucitava poznate prefikse (Bosna, Srbija, Hrvatska, CG, MK, EU, US — preko otvorenih datasetova; CSV u `db/seed/operators_*.csv`).
4. Pokrenuti `migrate_legacy.php` (kopira simplerate i outgoing podatke).
5. U Plugin Manageru: aktivirati `operator`, `lcr`, `billing_pro`. Deaktivirati `simplerate`, `simplebilling`, `outgoing` **tek nakon** sto se napravi shadow test (24h paralelno racunanje, uporeĐivanje rezultata).
6. Provjera kroz `quality_dashboard` i `margin_report`.

## 11. Out of scope (eksplicitno)

- Promjena PHP runtime-a / framework rewrite.
- Preuzimanje na Go/Node mikroservis (odbijeno u pitanju).
- Mijenjanje gateway pluginova (kannel/jasmin/...) — oni i dalje samo primaju `$smsc`.
- DLR processor refactor (osim sto cita `tblBillingPro` umjesto `tblBilling`).