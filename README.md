# Wonder Pets Kitchen POS

## Run with XAMPP

1. Make this project available under `C:\xampp\htdocs` (or configure an Apache alias to the project folder).
2. Start Apache and MySQL in the XAMPP Control Panel.
3. If setting up a new database, create `wonder_db` in phpMyAdmin (`http://localhost/phpmyadmin`) with the `utf8mb4` character set and `utf8mb4_unicode_ci` collation, then import `wonder_db.sql`. The script selects the existing database and creates its tables and starter products without deleting existing menu or sales data.
4. Open `http://127.0.0.1/wonder-pos/` when the project is in `C:\xampp\htdocs\wonder-pos`.

The local defaults match a standard XAMPP MySQL install: host `127.0.0.1`, port `3306`, user `root`, and an empty password. Override them with `POS_DB_HOST`, `POS_DB_PORT`, `POS_DB_NAME`, `POS_DB_USER`, and `POS_DB_PASSWORD` if your XAMPP credentials differ. An optional `POS_DB_CREDENTIALS` can point to a PHP file returning those credentials.

## Run the app and MySQL in Docker

Docker runs the PHP/Apache app and its own MySQL database. The MySQL port is not published to Windows; only the POS app is available at `http://127.0.0.1:8083`.

1. Copy `.env.example` to `.env` and replace all four password values with different random hexadecimal secrets. Keep `.env` private; it is ignored by Git. `POS_ADMIN_PASSWORD` is the password for the in-app Admin login button.
2. Run `docker compose up --build -d`.
3. Check `http://127.0.0.1:8083/api/health` returns `{"status":"ok"}`.
4. Open phpMyAdmin at `http://127.0.0.1:8084` and sign in with username `wonder` and the `MYSQL_ADMIN_PASSWORD` from `.env`.

phpMyAdmin is bound to localhost only. MySQL itself is not exposed on a host port. The database is initialized as `wonder_db`, with the menu tables and starter products from `wonder_db.sql`. MySQL persists its data in the `wonder_mysql_data` Docker volume. The POS app continues to use the restricted `wonder_pos_app` account; `wonder` is the phpMyAdmin login and can manage only `wonder_db`. The Docker app and XAMPP app use separate databases and do not synchronize.

The current XAMPP `wonder_db` menu and sales were copied into the Docker database during setup. Existing XAMPP data is left intact. After migration, use the Docker app at `http://127.0.0.1:8083` as the active version; any later changes made through the XAMPP app will not appear in Docker.

## Admin menu access

The menu is available to everyone, but only an authenticated admin can open Manage menu or save menu changes. Sign in with the `POS_ADMIN_PASSWORD` from the private `.env` file. The app keeps the admin login in an HTTP-only, `SameSite=Strict` session cookie and requires sign-in again after logging out or closing the browser. Menu writes are rejected by the server unless that session is authenticated.

For XAMPP, configure `POS_ADMIN_PASSWORD` in the environment Apache inherits before starting Apache. Admin login is deliberately unavailable when this password is missing.

Recent sales lists the latest 100 records chronologically, with the newest at the bottom, followed by the automatically calculated daily total and numeric date in the `Asia/Manila` timezone.
