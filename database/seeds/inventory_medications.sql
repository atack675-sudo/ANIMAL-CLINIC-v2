-- Inventory seed data (medications) for `animal_clinic_management`.`inventory`
-- Columns: item_name, category, quantity, unit_price (PHP), minimum_stock, expiration_date
-- NOTE: quantity, unit_price and expiration_date are SAMPLE values. Replace them with your real stock and prices.
-- If you already imported this file, remove those rows first to avoid duplicates:
--   DELETE FROM `inventory` WHERE `category` IN ('Vaccines & Preventives','Vitamins & General Immunity',
--     'Appetite, Blood Builders & Recovery','Skin, Coat & Allergy Support','Joint, Hip & Mobility Support',
--     'Digestive, Gut & Liver Health','Growth, Bone & Reproductive Development',
--     'Urinary, Kidney & Cardiac Support','Specialty / Exotic & Avian Vitamins');

USE `animal_clinic_management`;

-- Vaccines & Preventives
INSERT INTO `inventory` (`item_name`,`category`,`quantity`,`unit_price`,`minimum_stock`,`expiration_date`) VALUES
('4-in-1 Core Vaccine','Vaccines & Preventives',40,600.00,10,'2027-06-17'),
('5-in-1 Core Vaccine','Vaccines & Preventives',42,700.00,10,'2027-04-25'),
('6-in-1 Core Vaccine','Vaccines & Preventives',32,850.00,10,'2027-12-31'),
('Anti-Rabies Vaccine','Vaccines & Preventives',33,350.00,10,'2027-10-05'),
('Deworming (per dose)','Vaccines & Preventives',48,150.00,10,'2027-04-30'),
('Heartworm Preventive Injection','Vaccines & Preventives',59,1500.00,10,'2027-12-16');

-- Vitamins & General Immunity
INSERT INTO `inventory` (`item_name`,`category`,`quantity`,`unit_price`,`minimum_stock`,`expiration_date`) VALUES
('LC-Vit Syrup (60ml)','Vitamins & General Immunity',21,180.00,5,'2027-07-09'),
('LC-Vit Syrup (120ml)','Vitamins & General Immunity',17,320.00,5,'2028-08-18'),
('LC-Vit Plus Syrup (for Cats/Kittens)','Vitamins & General Immunity',28,350.00,5,'2027-08-11'),
('Papi MVP Syrup','Vitamins & General Immunity',22,250.00,5,'2027-09-01'),
('VetriScience Canine Plus Multivitamin Chews','Vitamins & General Immunity',16,1800.00,5,'2028-08-08'),
('VetriScience NuCat Multivitamin Chews','Vitamins & General Immunity',8,1600.00,5,'2028-12-31'),
('Nutramax Imuquin','Vitamins & General Immunity',9,1500.00,5,'2028-01-15'),
('Mondex Dextrose Powder','Vitamins & General Immunity',44,120.00,5,'2027-08-03'),
('Vetoquinol Viralys L-Lysine Gel','Vitamins & General Immunity',33,950.00,5,'2028-07-11'),
('Vetoquinol Viralys L-Lysine Powder','Vitamins & General Immunity',16,1100.00,5,'2028-01-13');

-- Appetite, Blood Builders & Recovery
INSERT INTO `inventory` (`item_name`,`category`,`quantity`,`unit_price`,`minimum_stock`,`expiration_date`) VALUES
('Papi Bion Plus','Appetite, Blood Builders & Recovery',16,280.00,5,'2028-12-22'),
('Hemavet','Appetite, Blood Builders & Recovery',19,350.00,5,'2028-03-23'),
('Pet-Tinic','Appetite, Blood Builders & Recovery',28,450.00,5,'2027-10-26'),
('Nutriblend Paste','Appetite, Blood Builders & Recovery',32,550.00,5,'2027-09-29'),
('VetMate Multivets Paste','Appetite, Blood Builders & Recovery',33,400.00,5,'2028-04-11'),
('Virbac Nutri-plus Gel','Appetite, Blood Builders & Recovery',32,650.00,5,'2027-12-03'),
('Royal Canin Recovery','Appetite, Blood Builders & Recovery',27,250.00,5,'2027-12-10'),
('Hill''s a/d Urgent Care','Appetite, Blood Builders & Recovery',35,280.00,5,'2027-09-08'),
('Emeraid Critical Care','Appetite, Blood Builders & Recovery',32,1200.00,5,'2027-08-04'),
('Oxbow Critical Care','Appetite, Blood Builders & Recovery',33,1100.00,5,'2027-08-01');

-- Skin, Coat & Allergy Support
INSERT INTO `inventory` (`item_name`,`category`,`quantity`,`unit_price`,`minimum_stock`,`expiration_date`) VALUES
('Coatshine Syrup','Skin, Coat & Allergy Support',34,300.00,5,'2027-12-28'),
('Vetoquinol Triglyceride OMEGA (Liquid)','Skin, Coat & Allergy Support',30,1400.00,5,'2028-11-26'),
('Vetoquinol Triglyceride OMEGA (Capsules)','Skin, Coat & Allergy Support',14,1600.00,5,'2028-04-17'),
('Virbac Megaderm','Skin, Coat & Allergy Support',15,1800.00,5,'2028-09-07'),
('Dermavet','Skin, Coat & Allergy Support',26,350.00,5,'2028-04-02'),
('Coat-G Syrup','Skin, Coat & Allergy Support',22,300.00,5,'2027-12-02'),
('Zesty Paws Omega-3 Skin & Coat Chews','Skin, Coat & Allergy Support',19,1500.00,5,'2028-02-05'),
('NaturVet Omega-3 Skin & Coat Chews','Skin, Coat & Allergy Support',17,1400.00,5,'2028-04-03'),
('Brewer''s Yeast with Garlic & Biotin Tablets','Skin, Coat & Allergy Support',31,650.00,5,'2028-10-19');

-- Joint, Hip & Mobility Support
INSERT INTO `inventory` (`item_name`,`category`,`quantity`,`unit_price`,`minimum_stock`,`expiration_date`) VALUES
('Nutramax Dasuquin (Small/Medium Dogs)','Joint, Hip & Mobility Support',13,2200.00,5,'2028-09-02'),
('Nutramax Dasuquin (Large Dogs)','Joint, Hip & Mobility Support',12,2800.00,5,'2027-08-14'),
('Nutramax Cosequin (Chewables)','Joint, Hip & Mobility Support',9,1800.00,5,'2028-11-06'),
('Nutramax Cosequin (Capsules)','Joint, Hip & Mobility Support',14,1700.00,5,'2027-11-16'),
('VetriScience GlycoFlex Stage 1','Joint, Hip & Mobility Support',20,1900.00,5,'2028-05-16'),
('VetriScience GlycoFlex Stage 2','Joint, Hip & Mobility Support',10,2100.00,5,'2028-10-13'),
('VetriScience GlycoFlex Stage 3','Joint, Hip & Mobility Support',14,2300.00,5,'2027-07-11'),
('Papi Chondroitin + Glucosamine Syrup','Joint, Hip & Mobility Support',36,380.00,5,'2027-08-19'),
('Papi Chondroitin + Glucosamine Tablets','Joint, Hip & Mobility Support',39,450.00,5,'2028-12-23'),
('Synoquin EFA','Joint, Hip & Mobility Support',17,1500.00,5,'2028-04-17');

-- Digestive, Gut & Liver Health
INSERT INTO `inventory` (`item_name`,`category`,`quantity`,`unit_price`,`minimum_stock`,`expiration_date`) VALUES
('Purina Pro Plan FortiFlora (Canine)','Digestive, Gut & Liver Health',81,50.00,10,'2028-05-24'),
('Purina Pro Plan FortiFlora (Feline)','Digestive, Gut & Liver Health',98,50.00,10,'2028-10-21'),
('Nutramax Proviable-DC','Digestive, Gut & Liver Health',17,1500.00,5,'2028-09-10'),
('Nutramax Proviable-Forte','Digestive, Gut & Liver Health',9,1900.00,5,'2027-09-04'),
('Papi Enzy-Vet','Digestive, Gut & Liver Health',23,350.00,5,'2028-09-28'),
('Digestive Enzyme Supplement','Digestive, Gut & Liver Health',37,600.00,5,'2027-08-06'),
('Pet-Tabs','Digestive, Gut & Liver Health',16,750.00,5,'2028-04-13'),
('Pro-Kolin+ (Anti-diarrheal Paste)','Digestive, Gut & Liver Health',35,700.00,5,'2028-08-30'),
('Liverolin','Digestive, Gut & Liver Health',24,380.00,5,'2028-06-30'),
('Papi Livwell','Digestive, Gut & Liver Health',36,350.00,5,'2028-05-21'),
('Samylin','Digestive, Gut & Liver Health',15,1200.00,5,'2028-09-15'),
('Nutramax Denamarin','Digestive, Gut & Liver Health',13,2200.00,5,'2027-11-20');

-- Growth, Bone & Reproductive Development
INSERT INTO `inventory` (`item_name`,`category`,`quantity`,`unit_price`,`minimum_stock`,`expiration_date`) VALUES
('Pet-Cal Tablets','Growth, Bone & Reproductive Development',34,400.00,5,'2027-09-28'),
('Calcidee Tablets','Growth, Bone & Reproductive Development',30,380.00,5,'2027-07-31'),
('Papi Calci-Plus Syrup','Growth, Bone & Reproductive Development',21,300.00,5,'2028-03-21'),
('Lactol Milk Replacer','Growth, Bone & Reproductive Development',19,900.00,5,'2028-02-09'),
('Esbilac Milk Replacer','Growth, Bone & Reproductive Development',14,1500.00,5,'2028-07-05'),
('KMR Milk Replacer','Growth, Bone & Reproductive Development',15,1500.00,5,'2027-08-22'),
('Folic Acid + Iron Drops','Growth, Bone & Reproductive Development',20,250.00,5,'2028-09-02');

-- Urinary, Kidney & Cardiac Support
INSERT INTO `inventory` (`item_name`,`category`,`quantity`,`unit_price`,`minimum_stock`,`expiration_date`) VALUES
('Nephrotec','Urinary, Kidney & Cardiac Support',27,900.00,5,'2028-12-14'),
('Renacure','Urinary, Kidney & Cardiac Support',23,850.00,5,'2027-10-19'),
('Papi Nephro-Care','Urinary, Kidney & Cardiac Support',28,750.00,5,'2028-12-15'),
('Vetoquinol Epakitin','Urinary, Kidney & Cardiac Support',23,1300.00,5,'2028-07-30'),
('Azodyl','Urinary, Kidney & Cardiac Support',13,2200.00,5,'2028-06-24'),
('Urinary-Care','Urinary, Kidney & Cardiac Support',22,700.00,5,'2027-11-02'),
('Cranberry + Vitamin C Chews','Urinary, Kidney & Cardiac Support',17,1100.00,5,'2027-11-28'),
('VetriScience Cardio Strength','Urinary, Kidney & Cardiac Support',10,1700.00,5,'2028-01-24'),
('CoQ10 + Taurine Supplement','Urinary, Kidney & Cardiac Support',36,1400.00,5,'2028-01-25');

-- Specialty / Exotic & Avian Vitamins
INSERT INTO `inventory` (`item_name`,`category`,`quantity`,`unit_price`,`minimum_stock`,`expiration_date`) VALUES
('Papi Multivitamins for Birds / Gamefowl / Rodents','Specialty / Exotic & Avian Vitamins',15,250.00,5,'2028-10-09'),
('Vita-Sol','Specialty / Exotic & Avian Vitamins',33,300.00,5,'2027-12-04'),
('Nekton-S','Specialty / Exotic & Avian Vitamins',23,600.00,5,'2028-03-15'),
('Vitamin C Drops (Guinea Pigs)','Specialty / Exotic & Avian Vitamins',15,280.00,5,'2027-10-28');
