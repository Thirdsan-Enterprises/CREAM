# Moon Rays: setting up its server

Moon Rays Hotel & Restaurants runs the same code as Cream, on **its own
server and database**. Nothing is shared between the two clients: logins,
sales, stock and customers are separate.

## What Moon Rays gets

| | |
|---|---|
| Branches | Kabale Kigongi (hotel + restaurant), Opposite Police, Kisoro, Kampala Ntinda (bar + restaurant) |
| Look | Moon Rays name, icon and night-blue and gold colours |
| Hotel (Kigongi) | Rooms and rates, bookings and walk-ins, folios, check-in and check-out, meals charged to the room |
| Bar (Ntinda) | Open tabs, spirits by the bottle and by the shot from one stock |
| Everything else | The same Sell screen, stock, procurement, accounts and LPOs, reports, receipts and Bluetooth printing as Cream |

**Every branch buys and keeps its own stock** (`STOCK_MODE=per_branch`, the
default on a Moon Rays server): there is no main store and nothing is sent
between branches. The owner records stock for each branch (Stocking >
Purchase, "Bought for which branch") and sets every price, from a computer
(the browser version) or a phone. Branch staff sell and see their own
branch's stock. Each branch's **Has a bar** and **Has hotel rooms**
switches are in **Settings > Branches**.

**Sample menu:** the server starts with a general menu at SAMPLE prices
(breakfast, lunch, snacks, drinks and beers everywhere; spirits and wine by
the bottle and the shot or glass at Ntinda; room service and 11 rooms at
Kigongi) and a kitchen stock list. Change prices in Settings > Prices &
menu and rooms in Hotel > Rooms & rates once the client confirms.

**Logo and brand:** docs/branding/moonrays (logo, lockups on dark and light).

## 1. The server (once)

A separate hosting account or small VPS (PHP 8.4, MySQL, SSL), so a problem
with one client's hosting never stops the other.

1. Create the site (e.g. `moonrays.example.com`) with SSL, and a MySQL
   database and user.
2. In GitHub, **Settings > Secrets and variables > Actions**, add:
   - Secrets: `MR_HOST`, `MR_USER`, `MR_SSH_KEY`, `MR_PORT`, `MR_APP_DIR`
     (the app folder), `MR_PHP_BIN` (the PHP 8.4 path).
   - Variable: `MR_HEALTH_URL` = `https://moonrays.example.com/up`.
3. On the server, in the app folder, create `.env` as for Cream but with:
   ```
   APP_NAME="Moon Rays"
   APP_BRAND=moonrays
   APP_URL=https://moonrays.example.com
   DB_DATABASE=... DB_USERNAME=... DB_PASSWORD=...
   ```
   then `php artisan key:generate --force`.
4. Run **Actions > Moon Rays · Deploy > Run workflow**. It uploads the
   code, migrates the database and builds the browser version at `/app`.
5. On the server: `php artisan db:seed --force` creates the four branches,
   the owner account (phone `0700000000`, password `password`: change it
   at first sign-in) and the sample menu, bar, room service and rooms.
6. To deploy Moon Rays on every merge from then on, add the repository
   variable `MOONRAYS_DEPLOY` = `true`.

## 2. The apps

- **Android:** **Actions > Mobile · Build Release APK > Run workflow**,
  with brand `moonrays` and server `https://moonrays.example.com/api`.
  It installs as its own app ("Moon Rays POS"), next to Cream if a phone
  has both.
- **iPhone and Mac:** `https://moonrays.example.com/app` in Safari, then
  Add to Home Screen (iPhone) or Add to Dock (Mac).

## 3. Before go-live (with the client's details)

- Replace the sample prices with the client's (Settings > Prices & menu),
  including spirits by the shot at Ntinda.
- Rooms and rates at Kigongi (Hotel > Rooms & rates).
- Staff accounts per branch (Settings > Users).
- Each branch's opening stock (Stocking > Purchase, per branch).
