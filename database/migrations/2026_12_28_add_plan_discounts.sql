-- Add fixed-currency admin discount columns to installment plans and plan products
-- Compatible with MariaDB 10.x+ / MySQL with IF NOT EXISTS support

ALTER TABLE `installment_plans`
  ADD COLUMN IF NOT EXISTS `original_amount` decimal(12,2) DEFAULT NULL AFTER `total_amount`,
  ADD COLUMN IF NOT EXISTS `discount_amount` decimal(12,2) NOT NULL DEFAULT '0.00' AFTER `original_amount`,
  ADD COLUMN IF NOT EXISTS `plan_discount_amount` decimal(12,2) NOT NULL DEFAULT '0.00' AFTER `discount_amount`,
  ADD COLUMN IF NOT EXISTS `discount_reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `plan_discount_amount`;

ALTER TABLE `installment_plan_products`
  ADD COLUMN IF NOT EXISTS `unit_price` decimal(12,2) DEFAULT NULL AFTER `quantity`,
  ADD COLUMN IF NOT EXISTS `discount_amount` decimal(12,2) NOT NULL DEFAULT '0.00' AFTER `unit_price`,
  ADD COLUMN IF NOT EXISTS `final_price` decimal(12,2) DEFAULT NULL AFTER `discount_amount`;
