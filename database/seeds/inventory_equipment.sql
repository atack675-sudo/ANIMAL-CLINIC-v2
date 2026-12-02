-- Equipment seed data for `animal_clinic_management`.`inventory`
-- Only item_name and category are set. The table defaults apply to the rest:
--   quantity = 0, unit_price = 0.00, minimum_stock = 5, expiration_date = NULL
-- Update quantity / unit_price after importing.
-- Run only once; re-importing will insert duplicate equipment rows.

USE `animal_clinic_management`;

-- 1. Examination & Basic Diagnostic Equipment
INSERT INTO `inventory` (`item_name`, `category`) VALUES
('Digital Thermometer (Rectal/Flexible Tip)', 'Examination & Basic Diagnostic Equipment'),
('Stethoscope (Pediatric/Veterinary)', 'Examination & Basic Diagnostic Equipment'),
('Otoscope', 'Examination & Basic Diagnostic Equipment'),
('Ophthalmoscope', 'Examination & Basic Diagnostic Equipment'),
('Digital Weighing Scale (Walk-on Platform)', 'Examination & Basic Diagnostic Equipment'),
('Digital Weighing Scale (Baby/Tray)', 'Examination & Basic Diagnostic Equipment'),
('Wood''s Lamp (UV)', 'Examination & Basic Diagnostic Equipment'),
('Glucometer', 'Examination & Basic Diagnostic Equipment'),
('Glucometer Test Strips', 'Examination & Basic Diagnostic Equipment'),
('Doppler Blood Pressure Monitor', 'Examination & Basic Diagnostic Equipment'),
('Blood Pressure Cuffs (Assorted Pet Sizes)', 'Examination & Basic Diagnostic Equipment'),
('Pulse Oximeter (Lingual Clip Sensor)', 'Examination & Basic Diagnostic Equipment');

-- 2. Laboratory & Testing Equipment
INSERT INTO `inventory` (`item_name`, `category`) VALUES
('Binocular Microscope', 'Laboratory & Testing Equipment'),
('Microscope Slides', 'Laboratory & Testing Equipment'),
('Cover Slips', 'Laboratory & Testing Equipment'),
('Immersion Oil', 'Laboratory & Testing Equipment'),
('Microhematocrit Centrifuge', 'Laboratory & Testing Equipment'),
('Refractometer', 'Laboratory & Testing Equipment'),
('Hematology Analyzer', 'Laboratory & Testing Equipment'),
('Blood Chemistry Analyzer', 'Laboratory & Testing Equipment'),
('Rapid Test Kit - Parvovirus', 'Laboratory & Testing Equipment'),
('Rapid Test Kit - Distemper', 'Laboratory & Testing Equipment'),
('Rapid Test Kit - 4Dx (Ehrlichia/Anaplasma/Lyme)', 'Laboratory & Testing Equipment'),
('Rapid Test Kit - FIV/FeLV', 'Laboratory & Testing Equipment'),
('Rapid Test Kit - Heartworm', 'Laboratory & Testing Equipment'),
('Urine Test Strips (Dipsticks)', 'Laboratory & Testing Equipment'),
('Fecal Flotation Solution', 'Laboratory & Testing Equipment');

-- 3. Surgical & Dental Instruments
INSERT INTO `inventory` (`item_name`, `category`) VALUES
('Autoclave / Steam Sterilizer', 'Surgical & Dental Instruments'),
('Ultrasonic Cleaner', 'Surgical & Dental Instruments'),
('Scalpel Handle', 'Surgical & Dental Instruments'),
('Mayo Scissors', 'Surgical & Dental Instruments'),
('Metzenbaum Scissors', 'Surgical & Dental Instruments'),
('Hemostats', 'Surgical & Dental Instruments'),
('Needle Holder', 'Surgical & Dental Instruments'),
('Tissue Forceps', 'Surgical & Dental Instruments'),
('Towel Clamps', 'Surgical & Dental Instruments'),
('Spay Hook (Snook Hook)', 'Surgical & Dental Instruments'),
('Dental Scaler (Ultrasonic)', 'Surgical & Dental Instruments'),
('Dental Polisher', 'Surgical & Dental Instruments'),
('Dental Extraction Kit', 'Surgical & Dental Instruments'),
('Electrocautery Unit', 'Surgical & Dental Instruments'),
('Surgical Suction Machine', 'Surgical & Dental Instruments');

-- 4. Anesthesia, Oxygen & Emergency Support
INSERT INTO `inventory` (`item_name`, `category`) VALUES
('Anesthesia Machine (Isoflurane/Sevoflurane Vaporizer)', 'Anesthesia, Oxygen & Emergency Support'),
('Anesthesia Scavenging System', 'Anesthesia, Oxygen & Emergency Support'),
('Oxygen Concentrator', 'Anesthesia, Oxygen & Emergency Support'),
('Oxygen Tank', 'Anesthesia, Oxygen & Emergency Support'),
('Oxygen Regulator', 'Anesthesia, Oxygen & Emergency Support'),
('Oxygen Flowmeter', 'Anesthesia, Oxygen & Emergency Support'),
('Endotracheal Tubes (Cuffed)', 'Anesthesia, Oxygen & Emergency Support'),
('Endotracheal Tubes (Uncuffed)', 'Anesthesia, Oxygen & Emergency Support'),
('Laryngoscope', 'Anesthesia, Oxygen & Emergency Support'),
('Ambu Bag (Small Animal)', 'Anesthesia, Oxygen & Emergency Support'),
('Ambu Bag (Large Animal)', 'Anesthesia, Oxygen & Emergency Support'),
('Multiparameter Patient Monitor', 'Anesthesia, Oxygen & Emergency Support'),
('Heating Pad', 'Anesthesia, Oxygen & Emergency Support'),
('Forced-Air Warming Blanket (Bair Hugger)', 'Anesthesia, Oxygen & Emergency Support');

-- 5. Fluid Therapy & Medication Administration
INSERT INTO `inventory` (`item_name`, `category`) VALUES
('IV Infusion Pump', 'Fluid Therapy & Medication Administration'),
('Syringe Pump', 'Fluid Therapy & Medication Administration'),
('IV Stand / Pole', 'Fluid Therapy & Medication Administration'),
('IV Catheter 18G', 'Fluid Therapy & Medication Administration'),
('IV Catheter 20G', 'Fluid Therapy & Medication Administration'),
('IV Catheter 22G', 'Fluid Therapy & Medication Administration'),
('IV Catheter 24G', 'Fluid Therapy & Medication Administration'),
('IV Catheter 26G', 'Fluid Therapy & Medication Administration'),
('Winged Infusion Set (Butterfly Needle)', 'Fluid Therapy & Medication Administration'),
('IV Administration Set (Macrodrip)', 'Fluid Therapy & Medication Administration'),
('IV Administration Set (Microdrip)', 'Fluid Therapy & Medication Administration'),
('IV Extension Set', 'Fluid Therapy & Medication Administration'),
('Syringe 1ml (Tuberculin)', 'Fluid Therapy & Medication Administration'),
('Syringe 3ml', 'Fluid Therapy & Medication Administration'),
('Syringe 5ml', 'Fluid Therapy & Medication Administration'),
('Syringe 10ml', 'Fluid Therapy & Medication Administration'),
('Syringe 20ml', 'Fluid Therapy & Medication Administration'),
('Hypodermic Needle 18G', 'Fluid Therapy & Medication Administration'),
('Hypodermic Needle 20G', 'Fluid Therapy & Medication Administration'),
('Hypodermic Needle 21G', 'Fluid Therapy & Medication Administration'),
('Hypodermic Needle 22G', 'Fluid Therapy & Medication Administration'),
('Hypodermic Needle 23G', 'Fluid Therapy & Medication Administration'),
('Hypodermic Needle 25G', 'Fluid Therapy & Medication Administration'),
('Hypodermic Needle 27G', 'Fluid Therapy & Medication Administration'),
('Pill Cutter', 'Fluid Therapy & Medication Administration'),
('Pill Crusher', 'Fluid Therapy & Medication Administration'),
('Pet Piller (Balling Gun)', 'Fluid Therapy & Medication Administration');

-- 6. Restraint, Wound Care & Hospitalization
INSERT INTO `inventory` (`item_name`, `category`) VALUES
('Muzzle (Nylon)', 'Restraint, Wound Care & Hospitalization'),
('Muzzle (Basket)', 'Restraint, Wound Care & Hospitalization'),
('Cat Restraint Bag', 'Restraint, Wound Care & Hospitalization'),
('Elizabethan Collar (Plastic) XS', 'Restraint, Wound Care & Hospitalization'),
('Elizabethan Collar (Plastic) S', 'Restraint, Wound Care & Hospitalization'),
('Elizabethan Collar (Plastic) M', 'Restraint, Wound Care & Hospitalization'),
('Elizabethan Collar (Plastic) L', 'Restraint, Wound Care & Hospitalization'),
('Elizabethan Collar (Plastic) XL', 'Restraint, Wound Care & Hospitalization'),
('Elizabethan Collar (Plastic) XXL', 'Restraint, Wound Care & Hospitalization'),
('Elizabethan Collar (Soft) XS', 'Restraint, Wound Care & Hospitalization'),
('Elizabethan Collar (Soft) S', 'Restraint, Wound Care & Hospitalization'),
('Elizabethan Collar (Soft) M', 'Restraint, Wound Care & Hospitalization'),
('Elizabethan Collar (Soft) L', 'Restraint, Wound Care & Hospitalization'),
('Elizabethan Collar (Soft) XL', 'Restraint, Wound Care & Hospitalization'),
('Elizabethan Collar (Soft) XXL', 'Restraint, Wound Care & Hospitalization'),
('Grooming & Surgical Clippers', 'Restraint, Wound Care & Hospitalization'),
('Clipper Blade #10', 'Restraint, Wound Care & Hospitalization'),
('Clipper Blade #40', 'Restraint, Wound Care & Hospitalization'),
('Clipper Blade #50', 'Restraint, Wound Care & Hospitalization'),
('Nail Trimmer', 'Restraint, Wound Care & Hospitalization'),
('Styptic Powder', 'Restraint, Wound Care & Hospitalization'),
('Cohesive Bandage (Vetrap)', 'Restraint, Wound Care & Hospitalization'),
('Gauze Pads', 'Restraint, Wound Care & Hospitalization'),
('Cotton Rolls', 'Restraint, Wound Care & Hospitalization'),
('Orthopedic Cast Padding', 'Restraint, Wound Care & Hospitalization'),
('Splints', 'Restraint, Wound Care & Hospitalization'),
('Surgical Tape', 'Restraint, Wound Care & Hospitalization'),
('Suture - Vicryl (Absorbable)', 'Restraint, Wound Care & Hospitalization'),
('Suture - PDS (Absorbable)', 'Restraint, Wound Care & Hospitalization'),
('Suture - Nylon (Non-absorbable)', 'Restraint, Wound Care & Hospitalization'),
('Suture - Prolene (Non-absorbable)', 'Restraint, Wound Care & Hospitalization'),
('Surgical Blade #10', 'Restraint, Wound Care & Hospitalization'),
('Surgical Blade #11', 'Restraint, Wound Care & Hospitalization'),
('Surgical Blade #15', 'Restraint, Wound Care & Hospitalization'),
('Stainless Steel Cage / Kennel', 'Restraint, Wound Care & Hospitalization'),
('Isolation Ward Cage', 'Restraint, Wound Care & Hospitalization'),
('Sharps Container', 'Restraint, Wound Care & Hospitalization'),
('Biohazard Waste Bin', 'Restraint, Wound Care & Hospitalization');

-- 7. Imaging Equipment
INSERT INTO `inventory` (`item_name`, `category`) VALUES
('Veterinary X-Ray Machine (Digital Radiography / DR System)', 'Imaging Equipment'),
('Lead Apron', 'Imaging Equipment'),
('Thyroid Shield', 'Imaging Equipment'),
('Portable Ultrasound Machine', 'Imaging Equipment');
