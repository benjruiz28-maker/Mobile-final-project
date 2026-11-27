-- Apply once after importing inventory_system.sql.
-- Product deletion must not cascade away its stock_logs audit row.
ALTER TABLE stock_logs DROP FOREIGN KEY fk_logs_product;
