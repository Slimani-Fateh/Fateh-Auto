START TRANSACTION;

INSERT IGNORE INTO manufacturers (id, name) VALUES (1, 'Fateh’s Auto');
INSERT IGNORE INTO categories (id, name, alias) VALUES
    (1, 'Sedan', 'sedans'), (2, 'SUV', 'crossovers'), (3, 'Electric', 'electric');

INSERT IGNORE INTO products
    (id, manufacturer_id, category_id, name, alias, short_description, description, price, image, meta_keywords, meta_description, meta_title)
VALUES
    (1, 1, 1, 'City One', 'city-one', 'Compact sedan for daily driving.', 'A compact city sedan with a 1.6 L engine and automatic transmission.', 2150000, 'sedan.webp', 'city, sedan', 'Compact sedan for daily driving.', 'City One — Fateh’s Auto'),
    (2, 1, 1, 'City Plus', 'city-plus', 'Comfortable sedan for everyday trips.', 'A city sedan with a 2.0 L engine and automatic transmission.', 2450000, 'sedan-2.webp', 'city, sedan', 'Comfortable sedan for everyday trips.', 'City Plus — Fateh’s Auto'),
    (3, 1, 1, 'City Pro', 'city-pro', 'The top version of the City sedan.', 'A daily sedan with upgraded trim, a 2.0 L engine and automatic transmission.', 2890000, 'sedan-3.webp', 'city, sedan', 'The top version of the City sedan.', 'City Pro — Fateh’s Auto'),
    (4, 1, 2, 'Cross One', 'cross-one', 'Versatile SUV for daily travel.', 'A versatile SUV with a 1.5 L engine and automatic transmission.', 2750000, 'suv-2.webp', 'cross, SUV', 'Versatile SUV for daily travel.', 'Cross One — Fateh’s Auto'),
    (5, 1, 2, 'Cross Plus', 'cross-plus', 'An SUV for city and weekend travel.', 'An all-wheel drive SUV with a 2.0 L engine for city and weekend travel.', 3200000, 'suv.webp', 'cross, SUV', 'An SUV for city and weekend travel.', 'Cross Plus — Fateh’s Auto'),
    (6, 1, 2, 'Cross Pro', 'cross-pro', 'The top version of the Cross SUV.', 'An all-wheel drive SUV with upgraded trim and a 2.0 L engine.', 3790000, 'suv-3.webp', 'cross, SUV', 'The top version of the Cross SUV.', 'Cross Pro — Fateh’s Auto'),
    (7, 1, 3, 'Volt One', 'volt-one', 'Electric model with up to 400 km of range.', 'An electric vehicle with up to 400 km of range for city driving.', 3400000, 'electric-3.webp', 'volt, electric', 'Electric model with up to 400 km of range.', 'Volt One — Fateh’s Auto'),
    (8, 1, 3, 'Volt Plus', 'volt-plus', 'Electric model with up to 480 km of range.', 'An electric vehicle with up to 480 km of range for longer trips.', 3950000, 'electric-2.webp', 'volt, electric', 'Electric model with up to 480 km of range.', 'Volt Plus — Fateh’s Auto'),
    (9, 1, 3, 'Volt Pro', 'volt-pro', 'Electric model with up to 550 km of range.', 'An electric vehicle with upgraded trim and up to 550 km of range.', 4500000, 'electric.webp', 'volt, electric', 'Electric model with up to 550 km of range.', 'Volt Pro — Fateh’s Auto');

INSERT IGNORE INTO product_properties (product_id, property_name, property_value) VALUES
    (1, 'Engine', '1.6 L'), (1, 'Transmission', 'Automatic'),
    (2, 'Engine', '2.0 L'), (2, 'Transmission', 'Automatic'),
    (3, 'Engine', '2.0 L'), (3, 'Transmission', 'Automatic'),
    (4, 'Engine', '1.5 L'), (4, 'Transmission', 'Automatic'),
    (5, 'Engine', '2.0 L'), (5, 'Drive', 'All-wheel drive'),
    (6, 'Engine', '2.0 L'), (6, 'Drive', 'All-wheel drive'),
    (7, 'Range', 'up to 400 km'), (7, 'Powertrain', 'Electric'),
    (8, 'Range', 'up to 480 km'), (8, 'Powertrain', 'Electric'),
    (9, 'Range', 'up to 550 km'), (9, 'Powertrain', 'Electric');

INSERT IGNORE INTO product_images (product_id, image, title)
SELECT id, image, CONCAT('Illustration of the ', name, ' model') FROM products WHERE id BETWEEN 1 AND 9;

COMMIT;
