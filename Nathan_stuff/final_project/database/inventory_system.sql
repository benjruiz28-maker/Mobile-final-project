-- Inventory System database (matches the assignment spec)
-- Import this in phpMyAdmin (Import tab). It creates the database and everything inside it.
-- WARNING: it drops and re-creates the four tables, so any data already in them is lost.

CREATE DATABASE IF NOT EXISTS inventory_system
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE inventory_system;

-- Drop children before parents so the foreign keys don't complain
DROP TABLE IF EXISTS stock_logs;
DROP TABLE IF EXISTS products;
DROP TABLE IF EXISTS categories;
DROP TABLE IF EXISTS users;

-- ---------------------------------------------------------------
-- 1. users
-- ---------------------------------------------------------------
CREATE TABLE users (
  id            INT NOT NULL AUTO_INCREMENT,
  full_name     VARCHAR(100) NOT NULL,
  email         VARCHAR(150) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,            -- made with PHP password_hash()
  role          ENUM('admin','staff') NOT NULL DEFAULT 'staff',
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------
-- 2. categories
-- ---------------------------------------------------------------
CREATE TABLE categories (
  id          INT NOT NULL AUTO_INCREMENT,
  name        VARCHAR(100) NOT NULL,
  description TEXT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_categories_name (name)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------
-- 3. products
-- Low stock = quantity < min_stock_threshold
-- ---------------------------------------------------------------
CREATE TABLE products (
  id                  INT NOT NULL AUTO_INCREMENT,
  category_id         INT NOT NULL,
  sku                 VARCHAR(50) NOT NULL,
  name                VARCHAR(150) NOT NULL,
  description         TEXT NULL,
  unit_price          DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  quantity            INT NOT NULL DEFAULT 0,
  min_stock_threshold INT NOT NULL DEFAULT 5,
  image_path          VARCHAR(255) NULL,          -- e.g. uploads/products/item_101.jpg
  updated_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_products_sku (sku),
  KEY idx_products_category (category_id),
  CONSTRAINT fk_products_category FOREIGN KEY (category_id)
    REFERENCES categories (id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ---------------------------------------------------------------
-- 4. stock_logs (audit trail)
-- ---------------------------------------------------------------
CREATE TABLE stock_logs (
  id               INT NOT NULL AUTO_INCREMENT,
  product_id       INT NOT NULL,
  user_id          INT NOT NULL,
  action_type      ENUM('CREATED','STOCK_IN','STOCK_OUT','UPDATED','DELETED') NOT NULL,
  quantity_changed INT NOT NULL DEFAULT 0,        -- +10 stock in, -3 stock out
  platform         ENUM('WEB','MOBILE') NOT NULL DEFAULT 'MOBILE',
  created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_logs_product (product_id),
  KEY idx_logs_user (user_id),
  CONSTRAINT fk_logs_product FOREIGN KEY (product_id)
    REFERENCES products (id) ON DELETE CASCADE,
  CONSTRAINT fk_logs_user FOREIGN KEY (user_id)
    REFERENCES users (id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------
-- Test data. Both users have the password:  admin123
-- ---------------------------------------------------------------
INSERT INTO users (full_name, email, password_hash, role) VALUES
('Admin User', 'admin@inventory.test', '$2y$10$n2NznFlUles0KPobEHIw0ulujNrVGNEEXqNl9mSLgeOrD0UZkFcZi', 'admin'),
('Staff User', 'staff@inventory.test', '$2y$10$n2NznFlUles0KPobEHIw0ulujNrVGNEEXqNl9mSLgeOrD0UZkFcZi', 'staff');

INSERT INTO categories (name, description) VALUES
('Electronics',     'Cables, mice, keyboards and other devices'),
('Office Supplies', 'Paper, pens and everyday office items'),
('Hardware',        'Tools and fittings');

INSERT INTO products (category_id, sku, name, description, unit_price, quantity, min_stock_threshold) VALUES
(1, 'ELEC-001', 'USB-C Cable',    '1 metre braided cable', 6.50,  40, 10),
(1, 'ELEC-002', 'Wireless Mouse', '2.4GHz optical mouse',  14.99,  3,  5),
(2, 'OFF-001',  'A4 Paper Ream',  '500 sheets, 80gsm',      5.25, 12, 10),
(3, 'HARD-001', 'Claw Hammer',    '16oz steel hammer',     11.00,  2,  3);

INSERT INTO stock_logs (product_id, user_id, action_type, quantity_changed, platform)
SELECT id, 1, 'CREATED', quantity, 'WEB' FROM products;
