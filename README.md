# BrightPath Scholarship Finder

Plain HTML/CSS/JS front end with a PHP + MySQL API (`api/index.php`).

## Run locally (XAMPP)
1. Put this folder in `htdocs/brightpath/` and start Apache + MySQL.
2. In phpMyAdmin, create an empty database named `brightpath`, click it, then Import `database.sql` (tables + sample data).
3. Open http://localhost/brightpath/ and register an account (there are no demo accounts).

## Deploy (InfinityFree or similar)
1. Create a database in the hosting panel, select it in phpMyAdmin, and import the same `database.sql`.
2. Edit `api/config.php` on the server with the host, database, user and password (turn `APP_DEBUG` off when it works).
3. Upload `index.html`, `styles.css` and `api/` to `htdocs/`.

## Administrator account
Grantors (scholarship providers) register as *pending* and cannot publish until an admin approves them.
To create the admin: register a normal account on the site, then in phpMyAdmin run
`UPDATE users SET role = 'admin', status = 'active' WHERE email = 'you@example.com';`
Existing databases: run `upgrade_admin.sql` once first. Fresh installs already include the new columns.
