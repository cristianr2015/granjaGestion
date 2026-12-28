CREATE TABLE IF NOT EXISTS user_preferences (
  username VARCHAR(60) PRIMARY KEY,
  theme ENUM('light','dark') NOT NULL
);

CREATE TABLE IF NOT EXISTS farm_brand (
  id TINYINT UNSIGNED PRIMARY KEY,
  logo MEDIUMBLOB NOT NULL,
  mime_type VARCHAR(20) NOT NULL
);

CREATE TABLE IF NOT EXISTS partners (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL UNIQUE,
  active BOOLEAN NOT NULL DEFAULT TRUE
);

CREATE TABLE IF NOT EXISTS animal_species (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL UNIQUE,
  active BOOLEAN NOT NULL DEFAULT TRUE,
  removed BOOLEAN NOT NULL DEFAULT FALSE
);

CREATE TABLE IF NOT EXISTS weighted_sales (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  lot_id INT UNSIGNED,
  seller_id INT UNSIGNED,
  deleted BOOLEAN NOT NULL DEFAULT FALSE,
  species VARCHAR(80) NOT NULL,
  delivered_on DATE NOT NULL,
  weight_kg DECIMAL(11,3) NOT NULL,
  price_per_kg DECIMAL(10,2) NOT NULL,
  status ENUM('pending','delivered','paid') NOT NULL DEFAULT 'pending',
  total DECIMAL(19,2) GENERATED ALWAYS AS (ROUND(weight_kg * price_per_kg, 2)) STORED,
  FOREIGN KEY (lot_id) REFERENCES lots(id),
  FOREIGN KEY (seller_id) REFERENCES users(id),
  INDEX (delivered_on, id)
);

CREATE TABLE IF NOT EXISTS contributions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  partner_id INT UNSIGNED NOT NULL,
  contributed_on DATE NOT NULL,
  amount DECIMAL(19,2) NOT NULL,
  reason VARCHAR(500) NOT NULL,
  FOREIGN KEY (partner_id) REFERENCES partners(id),
  INDEX (contributed_on, id)
);

CREATE TABLE IF NOT EXISTS lot_partner_funding (
  lot_id INT UNSIGNED NOT NULL,
  contribution_id INT UNSIGNED NOT NULL UNIQUE,
  PRIMARY KEY (lot_id, contribution_id),
  FOREIGN KEY (lot_id) REFERENCES lots(id),
  FOREIGN KEY (contribution_id) REFERENCES contributions(id)
);

CREATE TABLE IF NOT EXISTS mail_settings (
  id TINYINT UNSIGNED PRIMARY KEY,
  host VARCHAR(253) NOT NULL,
  port SMALLINT UNSIGNED NOT NULL,
  encryption ENUM('tls','ssl','none') NOT NULL,
  username VARCHAR(254) NOT NULL,
  SMTP_secret TEXT,
  sender VARCHAR(254) NOT NULL,
  recipients JSON NOT NULL,
  stock_alerts BOOLEAN NOT NULL DEFAULT FALSE
);

CREATE TABLE IF NOT EXISTS telegram_settings (
  id TINYINT UNSIGNED PRIMARY KEY,
  chat_id VARCHAR(17) NOT NULL,
  token_secret TEXT NOT NULL,
  stock_alerts BOOLEAN NOT NULL DEFAULT FALSE
);

CREATE TABLE IF NOT EXISTS lot_purchase_weights (
  lot_id INT UNSIGNED PRIMARY KEY,
  weight_kg DECIMAL(11,3) NOT NULL,
  price_per_kg DECIMAL(10,2) NOT NULL,
  total DECIMAL(19,2) GENERATED ALWAYS AS (ROUND(weight_kg * price_per_kg,2)) STORED,
  FOREIGN KEY (lot_id) REFERENCES lots(id)
);

CREATE TABLE IF NOT EXISTS feed_purchase_details (
  movement_id INT UNSIGNED PRIMARY KEY,
  purchase_unit ENUM('kg','bag') NOT NULL,
  quantity DECIMAL(11,3) NOT NULL,
  unit_price DECIMAL(10,2) NOT NULL,
  FOREIGN KEY (movement_id) REFERENCES forage_movements(id)
);

CREATE TABLE IF NOT EXISTS feed_partner_funding (
  movement_id INT UNSIGNED NOT NULL,
  contribution_id INT UNSIGNED NOT NULL UNIQUE,
  PRIMARY KEY (movement_id, contribution_id),
  FOREIGN KEY (movement_id) REFERENCES forage_movements(id),
  FOREIGN KEY (contribution_id) REFERENCES contributions(id)
);

CREATE TABLE IF NOT EXISTS sale_reservations (
  sale_id INT UNSIGNED PRIMARY KEY,
  customer VARCHAR(120) NOT NULL,
  estimated_weight_kg DECIMAL(11,3),
  delivered_at DATE,
  cancelled BOOLEAN NOT NULL DEFAULT FALSE,
  FOREIGN KEY (sale_id) REFERENCES weighted_sales(id)
);

CREATE TABLE IF NOT EXISTS cash_opening (
  account ENUM('cash','mp') PRIMARY KEY,
  balance DECIMAL(19,2) NOT NULL
);

CREATE TABLE IF NOT EXISTS partner_expenses (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  spent_on DATE NOT NULL,
  amount DECIMAL(19,2) NOT NULL,
  description VARCHAR(255) NOT NULL,
  actor VARCHAR(60) NOT NULL,
  spender VARCHAR(60),
  INDEX (spent_on,id)
);

CREATE TABLE IF NOT EXISTS expense_partner_funding (
  expense_id INT UNSIGNED NOT NULL,
  contribution_id INT UNSIGNED NOT NULL UNIQUE,
  PRIMARY KEY (expense_id,contribution_id),
  FOREIGN KEY (expense_id) REFERENCES partner_expenses(id),
  FOREIGN KEY (contribution_id) REFERENCES contributions(id)
);

CREATE TABLE IF NOT EXISTS cash_movements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  account ENUM('cash','mp') NOT NULL,
  movement_on DATE NOT NULL,
  kind ENUM('animal','feed','expense','sale','contribution','transfer','raffle','adjustment') NOT NULL,
  source_id INT UNSIGNED,
  amount DECIMAL(19,2) NOT NULL,
  description VARCHAR(255) NOT NULL,
  actor VARCHAR(60),
  spender VARCHAR(60),
  UNIQUE (kind, source_id),
  INDEX (movement_on,id)
);

CREATE TABLE IF NOT EXISTS raffles (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  draw_on DATE NOT NULL,
  ticket_price DECIMAL(10,2) NOT NULL,
  INDEX (draw_on,id)
);

CREATE TABLE IF NOT EXISTS raffle_tickets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  raffle_id INT UNSIGNED NOT NULL,
  number TINYINT UNSIGNED NOT NULL,
  first_name VARCHAR(80),
  last_name VARCHAR(80),
  seller_id INT UNSIGNED,
  paid_account ENUM('cash','mp'),
  paid_on DATE,
  revision INT UNSIGNED NOT NULL DEFAULT 0,
  UNIQUE (raffle_id, number),
  FOREIGN KEY (raffle_id) REFERENCES raffles(id),
  FOREIGN KEY (seller_id) REFERENCES users(id)
);

CREATE TABLE IF NOT EXISTS activity_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  happened_at DATETIME NOT NULL,
  actor VARCHAR(60) NOT NULL,
  action VARCHAR(40) NOT NULL,
  entity VARCHAR(20),
  entity_id BIGINT UNSIGNED,
  detail VARCHAR(255) NOT NULL DEFAULT '',
  INDEX (actor,id),
  INDEX (entity,entity_id,action)
);
