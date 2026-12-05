# FOODEX ↔ Arkan Connector — P0 Read-only Contract

Owner Issue: #4419. Single permanent branch: `feat/4419-arkan-integration`; Draft PR: #4420. **Not a production-ready connection claim.**

## Source authority and supported transports

The existing SQL Server database named `Foodex` / imported with `source_system=foodex_sqlserver` is confirmed by the owner to be the Arkan source. A local `.bak` must first be restored to a **disposable SQL Server instance**; no `.bak`, SQL data, credentials or public network endpoint may be committed. Never connect or change a production SQL Server merely from enabling P0.

- **Direct SQL**: read-only SQL Server login, PDO `pdo_sqlsrv`, encrypted connection with validated server certificate, bounded connection timeout, static `sys.tables/sys.columns` schema discovery. No arbitrary admin SQL execution. On shared hosting lacking drivers, display connector option.
- **Connector API**: service installed within the trusted Arkan network. The dashboard calls a configured HTTPS base URI with `Authorization: Bearer <token>`, `Accept: application/json`, no redirects, and bounded timeouts. The service itself holds independent **read-only SQL Server credentials**; never give SQL Server credentials to clients.
- Local/development and production connection configurations are encrypted independently with Laravel `APP_KEY` and stored as a platform setting. The UI never displays secrets.
- Both adapters expose the same `probe` and `schema` read contracts. **No import/price/stock/order write operation exists in P0.** Native FOODEX operation remains intact when the connection is disabled or unreachable.

## Versioned Connector endpoints to implement and certify inside Arkan network

All responses JSON. Return HTTP 401 for missing/invalid token, HTTP 503 for unreachable source, and no raw SQL/exception details.

### GET `/v1/health`

Response 200:

```json
{"ok":true,"database":"Foodex","source_system":"foodex_sqlserver"}
```

The adapter checks `ok=true` and `database` is a nonempty string. The connector must verify the underlying database identity and read permissions, not return a fabricated static healthy response.

### GET `/v1/schema`

Response 200:

```json
{
  "ok": true,
  "tables": [
    {"name":"wh_Customers","columns":[{"name":"ID","type":"int"},{"name":"Name_Ar","type":"nvarchar"}]},
    {"name":"wh_Items","columns":[{"name":"ID","type":"int"}]}
  ]
}
```

Discovery is allowlisted in both adapters to `wh_Customers`, `wh_Items`, `wh_PriceTypes`, `wh_ItemBarCodes`, `wh_Stores`, `wh_TransHeader`, `wh_TransDetails`, `wh_SalesReps`. The UI contains no customer rows/PII, only sanitized schema labels. Bound each response to 8 known tables and 80 columns per table. Prevent table and column data leaks through untrusted API responses.

Additional future endpoints for reading **paged** customers and products will be added only in P1/P2 with stable source IDs, idempotent source lineage, tenant scope and snapshot consistency contracts.

## P0 verification matrix and open blocker

1. Test OFF: `/admin/settings/arkan` loads for `SUPER_ADMIN`; forbidden for other roles. Existing FOODEX pricing, checkout and stock services remain untouched.
2. Save two connection profiles; verify encrypted values and retained credentials; switching the visible environment must not clone/overwrite the other environment’s settings.
3. Mock Connector GET health/schema and verify exactly allowed schema entries, no POST to remote, no returned secrets.
4. Test Direct SQL on the **actual restored local Arkan SQL Server backup** with read-only credentials. Confirm `wh_Customers` and `wh_Items` metadata/row counts and source lineage without importing business records.
5. Run a real Connector instance against that **same** restored backup, compare table/column sets and source fingerprint with Direct SQL, and test connection failure/retry/timeout, TLS, missing PHP driver, and reconnect.
6. Run Laravel feature/backend test, security, Pint, Arabic/English, responsive/route and Required CI on exact PR head.

**External acceptance blocker:** the local backup and its running restored SQL Server/Connector are not connected to this GitHub chat. Automated mocked Connector feature tests do not prove items 4–5. Do not check P0 as complete until evidenced.

## Operational safety

Keep API tokens/SQL credentials out of GitHub, ZIPs and debug logs; prohibit SQL schema mutation on both adapters. Use the master feature toggle and per-domain gates to keep FOODEX native OFF semantics. Future outbound Arkan order transfers are **P5 only** and require a separate audited, idempotent writing interface.
