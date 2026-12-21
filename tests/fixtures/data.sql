-- Minimal fixture data for MCP Server integration tests (fictional).
SET SQL_MODE = '';

INSERT INTO `language` (language_id, name, code, locale, image, directory, sort_order, status) VALUES
 (1, 'English', 'en-gb', 'en-US,en_US.UTF-8', 'gb.png', 'english', 1, 1);

INSERT INTO `store` (store_id, name, url, `ssl`) VALUES (2, 'Test US Store', 'http://us.example.test/', 'https://us.example.test/');

INSERT INTO `setting` (store_id, code, `key`, `value`, serialized) VALUES
 (0, 'config', 'config_name', 'Test Heli Store', 0),
 (0, 'config', 'config_url', 'https://shop.example.test/', 0),
 (0, 'config', 'config_language', 'en-gb', 0),
 (0, 'config', 'config_currency', 'SGD', 0),
 (0, 'config', 'config_customer_group_id', '1', 0),
 (0, 'config', 'config_processing_status', '["2","3"]', 1),
 (0, 'config', 'config_complete_status', '["5"]', 1),
 (0, 'config', 'config_mail_smtp_password', 'supersecret', 0),
 (0, 'config', 'config_encryption', 'abcdef123', 0),
 (0, 'config', 'config_email', 'owner@example.test', 0),
 (0, 'payment_paypal', 'payment_paypal_merchant_id', 'MERCHANT42', 0),
 (0, 'payment_paypal', 'payment_paypal_status', '1', 0),
 (0, 'module_mcp_server', 'module_mcp_server_status', '1', 0),
 (0, 'module_mcp_server', 'module_mcp_server_url_key', '1', 0);

INSERT INTO `currency` (currency_id, title, code, symbol_left, symbol_right, decimal_place, value, status) VALUES (1, 'Singapore Dollar', 'SGD', 'S$', '', '2', 1.0, 1);

INSERT INTO `user` (user_id, user_group_id, username, password, salt, firstname, lastname, email, status) VALUES (1, 1, 'admin', 'hash', 'salt', 'A', 'D', 'a@example.test', 1);

INSERT INTO `order_status` (order_status_id, language_id, name) VALUES (1,1,'Pending'),(2,1,'Processing'),(3,1,'Shipped'),(5,1,'Complete'),(7,1,'Canceled');

INSERT INTO `category` (category_id, parent_id, top, `column`, sort_order, status, date_added, date_modified) VALUES
 (10, 0, 1, 1, 1, 1, NOW(), NOW()), (11, 10, 0, 1, 2, 1, NOW(), NOW());
INSERT INTO `category_description` (category_id, language_id, name, description, meta_title, meta_description, meta_keyword) VALUES
 (10, 1, 'Helicopters', '&lt;p&gt;All helis&lt;/p&gt;', 'Helis', '', ''),
 (11, 1, 'Parts &amp; Upgrades', '', 'Parts', '', '');
INSERT INTO `category_path` (category_id, path_id, level) VALUES (10,10,0),(11,10,0),(11,11,1);
INSERT INTO `category_to_store` (category_id, store_id) VALUES (10,0),(11,0);

INSERT INTO `product` (product_id, model, sku, quantity, stock_status_id, manufacturer_id, price, tax_class_id, date_available, status, sort_order, date_added, date_modified) VALUES
 (100, 'HEL-100', 'HEL-100', 12, 7, 0, 199.0000, 0, '2026-01-01', 1, 1, '2026-01-01 10:00:00', '2026-01-01 10:00:00'),
 (101, 'BLD-7', 'BLD-7', 2, 7, 0, 15.5000, 0, '2026-01-01', 1, 2, '2026-01-02 10:00:00', '2026-01-02 10:00:00'),
 (102, 'OLD-1', 'OLD-1', 0, 7, 0, 5.0000, 0, '2026-01-01', 0, 3, '2026-01-03 10:00:00', '2026-01-03 10:00:00');
INSERT INTO `product_description` (product_id, language_id, name, description, tag, meta_title, meta_description, meta_keyword) VALUES
 (100, 1, 'Blade &quot;Pro&quot; 450 Heli', '&lt;p&gt;Great heli&lt;/p&gt;', 'heli', 'Blade Pro 450', 'desc', 'kw'),
 (101, 1, 'Main Blades 7&quot;', '&lt;p&gt;Blades&lt;/p&gt;', '', 'Blades', '', ''),
 (102, 1, 'Old Part', '', '', 'Old', '', '');
INSERT INTO `product_to_category` (product_id, category_id) VALUES (100,10),(101,11);
INSERT INTO `product_to_store` (product_id, store_id) VALUES (100,0),(101,0),(102,0);
INSERT INTO `product_special` (product_id, customer_group_id, priority, price, date_start, date_end) VALUES (100, 1, 1, 179.0000, '0000-00-00', '0000-00-00');
INSERT INTO `product_image` (product_id, image, sort_order) VALUES (100, 'catalog/heli-2.jpg', 1);

INSERT INTO `seo_url` (store_id, language_id, `query`, keyword) VALUES
 (0, 1, 'product_id=100', 'blade-pro-450'),
 (0, 1, 'category_id=10', 'helicopters'),
 (0, 1, 'information_id=4', 'about-us');

INSERT INTO `information` (information_id, bottom, sort_order, status) VALUES (4, 1, 1, 1);
INSERT INTO `information_description` (information_id, language_id, title, description, meta_title, meta_description, meta_keyword) VALUES
 (4, 1, 'About Us', '&lt;p&gt;We ship worldwide. Free shipping over $100.&lt;/p&gt;&lt;p&gt;Contact: us@example.test&lt;/p&gt;', 'About', '', '');
INSERT INTO `information_to_store` (information_id, store_id) VALUES (4, 0);

INSERT INTO `customer` (customer_id, customer_group_id, store_id, language_id, firstname, lastname, email, telephone, password, salt, token, code, status, safe, date_added) VALUES
 (500, 1, 0, 1, 'Jane', 'Pilot', 'jane@example.test', '555-0100', 'pwhash', 'saltz', 'tok', 'code1', 1, 0, '2026-02-01 09:00:00');
INSERT INTO `customer_group_description` (customer_group_id, language_id, name, description) VALUES (1, 1, 'Default', '');

INSERT INTO `order` (order_id, store_id, store_name, customer_id, customer_group_id, firstname, lastname, email, telephone, payment_method, shipping_method, total, order_status_id, currency_code, currency_value, date_added, date_modified) VALUES
 (9001, 0, 'Test', 500, 1, 'Jane', 'Pilot', 'jane@example.test', '555-0100', 'PayPal', 'Flat Rate', 214.00, 5, 'SGD', 1, NOW(), NOW()),
 (9002, 0, 'Test', 500, 1, 'Jane', 'Pilot', 'jane@example.test', '555-0100', 'PayPal', 'Flat Rate', 31.00, 2, 'SGD', 1, NOW(), NOW()),
 (9003, 0, 'Test', 0, 1, 'Guest', 'User', 'guest@example.test', '', '', '', 50.00, 0, 'SGD', 1, NOW(), NOW());
INSERT INTO `order_product` (order_id, product_id, name, model, quantity, price, total, tax, reward) VALUES
 (9001, 100, 'Blade &quot;Pro&quot; 450 Heli', 'HEL-100', 1, 199, 199, 0, 0),
 (9001, 101, 'Main Blades 7&quot;', 'BLD-7', 1, 15, 15, 0, 0),
 (9002, 101, 'Main Blades 7&quot;', 'BLD-7', 2, 15.5, 31, 0, 0);
INSERT INTO `order_total` (order_id, code, title, value, sort_order) VALUES (9001, 'total', 'Total', 214, 9), (9002, 'total', 'Total', 31, 9);
INSERT INTO `order_history` (order_id, order_status_id, notify, comment, date_added) VALUES (9001, 2, 0, '', NOW()), (9001, 5, 1, 'Done', NOW());

INSERT INTO `coupon` (coupon_id, name, code, type, discount, logged, shipping, total, date_start, date_end, uses_total, uses_customer, status, date_added) VALUES
 (1, '10% Off', 'SAVE10', 'P', 10, 0, 0, 0, '2026-01-01', '2026-12-31', 100, '1', 1, NOW());

INSERT INTO `extension` (type, code) VALUES ('payment', 'paypal'), ('module', 'mcp_server');
INSERT INTO `modification` (extension_install_id, name, code, author, version, link, xml, status, date_added) VALUES (0, 'Test Mod', 'test_mod', 'me', '1.0', '', '<modification/>', 1, NOW());
