-- Notify active administrators when inventory enters low-stock or out-of-stock status.
DELIMITER $$

DROP TRIGGER IF EXISTS trg_inventory_low_stock_insert$$
CREATE TRIGGER trg_inventory_low_stock_insert AFTER INSERT ON Inventory FOR EACH ROW
BEGIN
    IF NEW.quantity<=0 THEN
        INSERT IGNORE INTO Notifications(user_id,category,title,message,link,event_key)
        SELECT user_id,'inventory','Inventory out of stock',
               CONCAT(NEW.item_name,' is out of stock.'),
               'admin/inventory.php',CONCAT('out_of_stock:',NEW.inventory_id)
        FROM Users WHERE `role`='admin' AND status='active';
    ELSEIF NEW.quantity<=NEW.minimum_stock THEN
        INSERT IGNORE INTO Notifications(user_id,category,title,message,link,event_key)
        SELECT user_id,'inventory','Low inventory stock',
               CONCAT(NEW.item_name,' is low (',NEW.quantity,' left; minimum ',NEW.minimum_stock,').'),
               'admin/inventory.php',CONCAT('low_stock:',NEW.inventory_id)
        FROM Users WHERE `role`='admin' AND status='active';
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_inventory_low_stock$$
CREATE TRIGGER trg_inventory_low_stock AFTER UPDATE ON Inventory FOR EACH ROW
BEGIN
    IF NEW.quantity<=0 AND OLD.quantity>0 THEN
        INSERT IGNORE INTO Notifications(user_id,category,title,message,link,event_key)
        SELECT user_id,'inventory','Inventory out of stock',
               CONCAT(NEW.item_name,' is out of stock.'),
               'admin/inventory.php',CONCAT('out_of_stock:',NEW.inventory_id,':',UUID())
        FROM Users WHERE `role`='admin' AND status='active';
    ELSEIF NEW.quantity>0 AND NEW.quantity<=NEW.minimum_stock
       AND (OLD.quantity<=0 OR OLD.quantity>OLD.minimum_stock) THEN
        INSERT IGNORE INTO Notifications(user_id,category,title,message,link,event_key)
        SELECT user_id,'inventory','Low inventory stock',
               CONCAT(NEW.item_name,' is low (',NEW.quantity,' left; minimum ',NEW.minimum_stock,').'),
               'admin/inventory.php',CONCAT('low_stock:',NEW.inventory_id,':',UUID())
        FROM Users WHERE `role`='admin' AND status='active';
    END IF;

    IF NEW.quantity>OLD.quantity THEN
        INSERT IGNORE INTO Notifications(user_id,category,title,message,link,event_key)
        SELECT user_id,'inventory','Inventory stock replenished',
               CONCAT(NEW.item_name,' stock increased to ',NEW.quantity,'.'),
               'admin/inventory.php',CONCAT('stock_in:',NEW.inventory_id,':',UNIX_TIMESTAMP())
        FROM Users WHERE `role`='admin' AND status='active';
    END IF;
END$$

DELIMITER ;

-- Notify administrators about low/out-of-stock items that already exist.
INSERT IGNORE INTO Notifications(user_id,category,title,message,link,event_key)
SELECT u.user_id,'inventory','Inventory out of stock',
       CONCAT(i.item_name,' is out of stock.'),
       'admin/inventory.php',CONCAT('out_of_stock:',i.inventory_id)
FROM Inventory i
JOIN Users u ON u.`role`='admin' AND u.status='active'
WHERE i.quantity<=0;

INSERT IGNORE INTO Notifications(user_id,category,title,message,link,event_key)
SELECT u.user_id,'inventory','Low inventory stock',
       CONCAT(i.item_name,' is low (',i.quantity,' left; minimum ',i.minimum_stock,').'),
       'admin/inventory.php',CONCAT('low_stock:',i.inventory_id)
FROM Inventory i
JOIN Users u ON u.`role`='admin' AND u.status='active'
WHERE i.quantity>0 AND i.quantity<=i.minimum_stock;
