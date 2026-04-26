# Test plan: Operator routing + Billing Pro (2.0)

## Preconditions

1. Backup DB.
2. Apply `db/playsms-upgrade_1.4.7_to_2.0.sql` then `db/playsms-2.0-indexes.sql` (indexes may error if re-run).
3. Run `php web/plugin/feature/operator/install/seed_operators.php`.
4. In **Plugin manager** (uid=1 registry): enable `operator`, `lcr`, `billing_pro`; disable `simplerate`, `simplebilling`, `outgoing` only after validation.

## Manual scenarios

| # | Scenario | Steps | Expected |
|---|----------|-------|----------|
| 1 | Per-user sell override | Add `tblSellRate` uid>0 for one operator; send as that user | Charge matches override |
| 2 | LCR vs priority | Two routes same operator: strategy `lcr` with different buy rates | Cheaper SMSC chosen (see `storage/log/lcr/route_decisions.log`) |
| 3 | Priority routing | strategy `priority`, different priorities | Lower priority number wins |
| 4 | HLR fallback | Set country `hlr_strategy=optional`, no prefix; mock provider | Optional HLR path attempted; falls back if provider absent |
| 5 | DLR failover | Route with `enable_failover=1`, multiple candidates; force DLR fail | **No** automatic credit refund; `lcr_failover_resend` creates new attempt without second debit (`playsms_skip_billing`); `tblRouteFailoverLog` row |
| 6 | Anti-loop | Set `lcr_max_route_attempts` low in config | Stops after max attempts |
| 7 | Shadow mode | Registry `feature/lcr` key `shadow_mode` = `1` | `tblLcrShadowLog` populated; legacy SMSC used |
| 8 | Webservices | `op=ORESOLVE&msisdn=...`, `op=QUOTE&to=...`, `op=MREPORT&date_from=...` | JSON OK / margin rows |

## SQL checks

```sql
-- Margin sanity (final rows)
SELECT SUM(margin), SUM(sell_charge), SUM(buy_charge) FROM playsms_tblBillingPro WHERE status=1;

-- Orphan billing
SELECT COUNT(*) FROM playsms_tblBillingPro b LEFT JOIN playsms_tblSMSOutgoing o ON o.smslog_id=b.smslog_id WHERE o.smslog_id IS NULL;
```

## Bill-on-submit (no DLR / gateway-reject refunds)

Policy: credit is debited at `rate_cansend` / submit; `billing_deduct` / `billing_post` writes a **final** billing row (`status=1`). Failed DLR (`p_status=2`) and gateway `sendsms` failure **do not** restore credit. LCR DLR failover may resend without double debit.

| ID | Scenario | Steps | Expected |
|----|----------|-------|----------|
| **A** | Happy path | Send SMS; note `adhoc_credit` after cansend; after DLR delivered (`p_status=1` or `3`) | `tblBillingPro` / `tblBilling` row has `status=1` immediately after successful submit (deduct); after DLR, status stays `1`; balance unchanged from post-cansend |
| **B** | DLR fail, no failover | Send on route **without** failover; force DLR failed (`p_status=2`) | Billing row stays `status=1`; user balance does **not** increase; quality/failed stat increments as usual |
| **C** | DLR fail + failover | Route with `enable_failover=1` and multiple candidates; DLR fail then failover resend | Original debit only once; second leg does not debit again (verify balance and optional log that resend used skip flag); `tblRouteFailoverLog` populated |
| **D** | Gateway reject at submit | Provoke gateway `sendsms` returning false after cansend debited | Credit remains deducted (no automatic refund); typically **no** billing row if `billing_deduct` never ran—balance stays lower per policy |

## Regression

- Existing WS: `PV`, `CR`, `DS` unchanged.
- Login with legacy MD5 user → password upgraded to bcrypt + `password_algo` set.

## Performance

- Under load, confirm APCu/static cache hits (optional logging).
- Explain `SELECT ... tblOperatorPrefix` uses `prefix` + `prefix_len` index.
