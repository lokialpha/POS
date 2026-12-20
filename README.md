# Ace POS

Ace POS is a local point-of-sale workspace with a cashier register, owner dashboard and separate platform console. The interface supports English, Burmese and Thai. Prices use whole kyat for MMK and two decimal places for THB and USD.

| Area | Features |
| --- | --- |
| Register | Product photos, categories, favorites, barcode search, held carts, offline cash sales, optional cashier shifts and receipts |
| Inventory | Stock counts, opening costs, weighted average valuation, supplier purchases, purchase returns and transfers between branches |
| Accounting | Customer credit, supplier balances, partial customer returns, expenses, daily closing, sales and profit reports with Excel export |

QR and bank payments require manual confirmation with the payment provider. The POS records the payment and reference. It does not process transfers.

## Run an existing local installation

Start Docker Desktop and run the following command from this directory.

```sh
sh scripts/start-local.sh
```

Open the [store](http://127.0.0.1:3101) or [platform console](http://127.0.0.1:3100) on the same computer. Keep the terminal open. See [Local POS operations](LOCAL-POS.md) for upgrades, backups, cash drawers, reports and troubleshooting. Existing databases need a verified backup before applying pending migrations.

## Set up a fresh local demo

Use a new development environment with Docker Compose v2, Python 3, Node.js and pnpm. The frontend workflow specifies the Node.js and pnpm versions. Run the commands from the repository root. The active Laravel API lives in `api/`. The root Laravel files belong to the earlier application.

Check for an existing Compose project named `pos` and volumes named `pos_postgres_data` or `pos_redis_data` first. If any exist, use the existing installation instructions above. The following procedure provisions an empty stack and sets database roles.

1. Create local configuration files. Set a unique random `POSTGRES_PASSWORD` in `infra/.env` before continuing. Keep the default database and bootstrap user names. Keep all generated passwords, service keys and database archives private.

```sh
umask 077
cp -n infra/.env.example infra/.env
for service in tenant login platform migrate; do
  cp -n "infra/env/$service.env.example" "infra/env/$service.env"
done
for app in pos console; do
  cp -n "frontend/$app/.env.example" "frontend/$app/.env.local"
done
```

2. Build the PHP runtime, generate local secrets and initialize PostgreSQL and Redis. Only run the role setup against the intended fresh database.

```sh
docker compose -f infra/compose.yaml build api
python3 infra/scripts/create-secrets.py
docker compose -f infra/compose.yaml up -d --wait postgres redis
python3 infra/scripts/apply-roles.py pos
docker compose -f infra/compose.yaml --profile migrate run --rm --no-deps migrate
```

3. Create a store owner and a cashier. Choose separate passwords of 16–64 bytes at the interactive prompts. These example accounts belong to a new local store. For the optional platform demo, review the empty-database requirements of `pos:demo` in [the local guide](LOCAL-POS.md) before creating any users.

```sh
docker compose -f infra/compose.yaml --profile migrate run --rm --no-deps migrate php artisan pos:provision ace-market owner owner@ace.test "Demo Owner" --new-shop="Ace Market"
docker compose -f infra/compose.yaml --profile migrate run --rm --no-deps migrate php artisan pos:provision ace-market cashier cashier@ace.test "Demo Cashier" --branch=MAIN
```

4. Install the locked frontend dependencies, build the apps and start Ace POS.

```sh
pnpm install --frozen-lockfile --filter @pos/access --filter @pos/money --filter @pos/console --filter @pos/pos
pnpm --filter @pos/pos --filter @pos/console build
sh scripts/start-local.sh
```

Sign in at the store as the owner. Create products and receive stock through Purchases or enter the opening unit cost under Stock value. Earlier receipts keep their saved costs. Sign in separately as the cashier to record a sale. The source distribution excludes local inventory, photos uploaded to the database, user accounts and sales records.

See the [pilot checklist](PILOT.md) for 58 mm and 80 mm receipt printing, scanner and cash drawer checks, concurrent checkout, recovery and rollout preparation.

## Development and verification

- `frontend/pos` and `frontend/console` hold the two Next.js apps. Shared interface and money logic live in `packages/`.
- `api/` serves the tenant, login and platform roles. Docker, PostgreSQL and Redis configuration lives in `infra/`.
- `contracts/` contains money examples and sync schemas. Run `node scripts/validate-contracts.mjs` and `pnpm --filter @pos/money test`.
- [Local verification](LOCAL-POS.md#local-verification) covers browser and backend checks. The PostgreSQL suite replaces fixtures. Use an isolated disposable test stack with its own storage, network, roles and credentials.

## 📬 Contact

If you’d like to discuss this project or collaborate:

- 📧 **Email:** alphavat.mm@gmail.com  
- 🌐 **Portfolio:** https://lokialpha.site  
- 🐙 **GitHub:** https://github.com/lokialpha

---

> **Build simple systems. Learn deeply. 🚀**
