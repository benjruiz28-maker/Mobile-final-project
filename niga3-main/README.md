# Warehouse Management Portal

## Login database

The portal shares the login project's MySQL database and user records: `user_info.user`.
It expects the existing `user` table to provide `user_id`, `username`, `first_name`,
`last_name`, `password`, and `status` columns. Only accounts with `status = 1` can log in.
Passwords are checked using the MD5 format used by the login project.

The connection in `php/core/connection.php` matches the login project's local XAMPP
defaults (`localhost`, database `user_info`, MySQL user `root`, no password). Update
those settings there if the local MySQL credentials differ.

## Inventory database

The portal reads inventory data from the existing `inventory_system` database through
`php/core/inventory_connection.php`. The authenticated dashboard requests
`php/data/get_inventory.php`, which returns categories and products for display; the
valuation PDF also reads its report data from this database. The separate inventory
connection leaves the `user_info` login connection unchanged.

No SQL dump is imported or schema changed by the portal. The current local
`inventory_system` database is reachable but contains no rows. Its `unit_price` column
is defined as `DECIMAL(65,0)`, so the portal exposes inventory as read-only rather than
creating or editing products with prices that could lose fractional cents. Add records
through phpMyAdmin only if appropriate, and update the database schema before enabling
write operations.