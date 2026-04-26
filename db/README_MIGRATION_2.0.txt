1. playsms-upgrade_1.4.7_to_2.0.sql — schema (operators, rates, routes, billing_pro, audit, shadow log, alters).
2. playsms-2.0-indexes.sql — extra indexes (may fail if indexes already exist).
3. php web/plugin/feature/operator/install/seed_operators.php — minimal operators/prefixes.
4. php web/plugin/feature/operator/install/migrate_legacy.php — optional legacy simplerate/outgoing import.
5. Enable plugins operator, lcr, billing_pro in admin; disable simplerate/simplebilling/outgoing after shadow test.
