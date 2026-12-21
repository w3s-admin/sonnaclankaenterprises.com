-- Adds the client-entered "Stock ID No" (e.g. "SBCL 1234") to vehicles.
-- Run once, BEFORE deploying the matching code: saving a vehicle needs this column.
-- Only adds a column and an index; existing rows keep their data and get NULL.
-- Running it twice stops with "Duplicate column name" and changes nothing.

ALTER TABLE `advert`
  ADD COLUMN `stock_no` varchar(50) DEFAULT NULL,
  ADD INDEX `idx_advert_stock_no` (`stock_no`);
