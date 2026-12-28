CREATE TABLE users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(60) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  is_admin BOOLEAN NOT NULL DEFAULT FALSE,
  deleted_at DATETIME,
  auth_revision INT UNSIGNED NOT NULL DEFAULT 1
);

CREATE TABLE lots (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  species VARCHAR(80) NOT NULL,
  details TEXT NOT NULL,
  purchased_on DATE NOT NULL,
  quantity INT UNSIGNED NOT NULL,
  remaining INT UNSIGNED NOT NULL,
  purchase_price DECIMAL(14,2) NOT NULL,
  fixed_purchase_total DECIMAL(19,2),
  sale_price DECIMAL(14,2) NOT NULL,
  photo LONGBLOB,
  photo_type VARCHAR(30)
);

CREATE TABLE forage (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL UNIQUE,
  stock DECIMAL(14,3) NOT NULL DEFAULT 0,
  minimum DECIMAL(14,3) NOT NULL,
  purchase_price DECIMAL(14,2) NOT NULL DEFAULT 0,
  average_cost DECIMAL(17,6) NOT NULL DEFAULT 0
);

CREATE TABLE forage_movements (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  forage_id INT UNSIGNED NOT NULL,
  lot_id INT UNSIGNED,
  animal_number INT UNSIGNED,
  movement_on DATE NOT NULL,
  kind ENUM('purchase','consumption') NOT NULL,
  quantity DECIMAL(14,3) NOT NULL,
  unit_cost DECIMAL(17,6) NOT NULL,
  FOREIGN KEY (forage_id) REFERENCES forage(id),
  FOREIGN KEY (lot_id) REFERENCES lots(id),
  INDEX (movement_on),
  INDEX (lot_id)
);

CREATE TABLE sales (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  lot_id INT UNSIGNED NOT NULL,
  sold_on DATE NOT NULL,
  quantity INT UNSIGNED NOT NULL,
  unit_price DECIMAL(14,2) NOT NULL,
  FOREIGN KEY (lot_id) REFERENCES lots(id),
  INDEX (sold_on)
);
