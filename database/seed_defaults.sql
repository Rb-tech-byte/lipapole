-- LipaPole ERP Clean Reference Seeds (roles, permissions, currencies, tax_rates, dropdown_options, non-secret defaults)
SET FOREIGN_KEY_CHECKS=0;
SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!50503 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

LOCK TABLES `roles` WRITE;
/*!40000 ALTER TABLE `roles` DISABLE KEYS */;
INSERT INTO `roles` (`id`, `role_name`, `role_slug`, `description`, `created_at`) VALUES (1,'Administrator','admin','System administrator with full access','2026-05-07 09:07:14'),(3,'Customer','customer','End customer role','2026-05-07 09:07:14'),(13,'Dev','_ev','developer account','2026-05-07 19:48:34'),(15,'wolinetx','wolinetx','future ai agents','2026-05-08 19:55:26'),(16,'Staff','staff','Staff role with elevated permissions','2026-05-10 23:20:23');
/*!40000 ALTER TABLE `roles` ENABLE KEYS */;
UNLOCK TABLES;

LOCK TABLES `permissions` WRITE;
/*!40000 ALTER TABLE `permissions` DISABLE KEYS */;
INSERT INTO `permissions` (`id`, `perm_name`, `perm_slug`, `description`, `created_at`) VALUES (1,'View Admin Dashboard','view_dashboard_admin','Access to administrative dashboard stats','2026-05-07 09:07:14'),(2,'View User Dashboard','view_dashboard_user','Access to user-level dashboard stats','2026-05-07 09:07:14'),(3,'Manage Users','manage_users','Ability to create, edit, and delete users','2026-05-07 09:07:14'),(4,'Manage Roles','manage_roles','Ability to manage roles and permissions','2026-05-07 09:07:14'),(5,'View Installments','view_installments','Ability to view installment lists','2026-05-07 09:07:14'),(6,'Manage Installments','manage_installments','Ability to add, edit, and delete installments','2026-05-07 09:07:14'),(7,'View Reports','view_reports','Access to financial and system reports','2026-05-07 09:07:14'),(8,'System Settings','manage_settings','Ability to change system-wide settings','2026-05-07 09:07:14'),(9,'Impersonate Users','impersonate_user','Ability to login as another user','2026-05-07 09:07:14'),(39,'Access Dashboard','access_dashboard','General access to the dashboard','2026-05-08 12:10:45'),(40,'Access Products','access_products','Ability to browse products','2026-05-08 12:10:45'),(41,'Apply for Installments','apply_installments','Ability to create a new installment plan','2026-05-08 12:10:45'),(42,'Pay Installments','pay_installments','Ability to record payments for own plans','2026-05-08 12:10:45'),(59,'Manage Backups','manage_backups','Auto-generated permission','2026-05-08 20:11:57'),(60,'View Audit Logs','view_audit_logs','Auto-generated permission','2026-05-08 20:11:57'),(61,'Manage Sessions','manage_sessions','Auto-generated permission','2026-05-08 20:11:57'),(80,'Manage Products','manage_products','Auto-generated permission','2026-05-08 20:13:13'),(81,'Customer Dashboard','dashboard.customer','Access customer dashboard','2026-05-09 11:15:23'),(82,'Staff Dashboard','dashboard.staff','Access staff dashboard','2026-05-09 11:15:23'),(83,'Admin Dashboard','dashboard.admin','Access admin dashboard','2026-05-09 11:15:23'),(84,'View Products','products.view','Browse product catalog','2026-05-09 11:15:23'),(85,'Create Products','products.create','Add new products','2026-05-09 11:15:23'),(86,'Edit Products','products.edit','Modify product details','2026-05-09 11:15:23'),(87,'Delete Products','products.delete','Remove products from catalog','2026-05-09 11:15:23'),(88,'View Own Installments','installments.view.own','View personal installment plans','2026-05-09 11:15:23'),(89,'View All Installments','installments.view.all','View every customer installment','2026-05-09 11:15:23'),(90,'Create Installments','installments.create','Apply for installment plans','2026-05-09 11:15:23'),(91,'Manage Installments','installments.manage','Administer installment plans','2026-05-09 11:15:23'),(92,'Cancel Own Installment','installments.cancel.own','Cancel personal installment plan','2026-05-09 11:15:23'),(93,'Cancel Any Installment','installments.cancel.any','Cancel any installment plan','2026-05-09 11:15:23'),(94,'View Own Payments','payments.view.own','View personal payment history','2026-05-09 11:15:23'),(95,'View All Payments','payments.view.all','View every payment record','2026-05-09 11:15:23'),(96,'Make Payments','payments.make','Submit new payments','2026-05-09 11:15:23'),(97,'Verify Payments','payments.verify','Approve offline/manual payments','2026-05-09 11:15:23'),(98,'Process Refunds','payments.refund','Issue refunds to customers','2026-05-09 11:15:23'),(105,'View Users','users.view','View user accounts','2026-05-09 11:15:23'),(106,'Create Users','users.create','Create new user accounts','2026-05-09 11:15:23'),(107,'Edit Users','users.edit','Modify user accounts','2026-05-09 11:15:23'),(108,'Delete Users','users.delete','Delete user accounts','2026-05-09 11:15:23'),(109,'Manage Staff Accounts','users.manage.staff','Create and manage staff','2026-05-09 11:15:23'),(110,'Manage Roles','roles.manage','Configure RBAC roles','2026-05-09 11:15:23'),(111,'Manage Permissions','permissions.manage','Configure RBAC permissions','2026-05-09 11:15:23'),(112,'View Reports','reports.view','Access analytics reports','2026-05-09 11:15:23'),(113,'Export Reports','reports.export','Download report files','2026-05-09 11:15:23'),(114,'View Analytics','analytics.view','Access dashboard analytics','2026-05-09 11:15:23'),(115,'View Settings','settings.view','View system settings','2026-05-09 11:15:23'),(116,'Edit Settings','settings.edit','Modify system settings','2026-05-09 11:15:23'),(117,'System Backup','system.backup','Perform database backups','2026-05-09 11:15:23'),(118,'Maintenance Mode','system.maintenance','Toggle maintenance mode','2026-05-09 11:15:23'),(119,'View Audit Logs','audit.logs.view','View activity audit logs','2026-05-09 11:15:23'),(120,'Send Notifications','notifications.send','Send system notifications','2026-05-09 11:15:23'),(121,'Manage Notifications','notifications.manage','Configure notification settings','2026-05-09 11:15:23'),(122,'AI Chat Access','ai.chat.use','Interact with AI assistant','2026-05-09 11:15:23'),(123,'Manage Support','support.manage','Handle support tickets','2026-05-09 11:15:23');
/*!40000 ALTER TABLE `permissions` ENABLE KEYS */;
UNLOCK TABLES;

LOCK TABLES `role_permissions` WRITE;
/*!40000 ALTER TABLE `role_permissions` DISABLE KEYS */;
INSERT INTO `role_permissions` (`role_id`, `perm_id`) VALUES (1,1),(13,1),(1,2),(13,2),(1,3),(13,3),(1,4),(13,4),(1,5),(13,5),(1,6),(13,6),(1,7),(13,7),(1,8),(13,8),(1,9),(13,9),(1,39),(1,40),(1,41),(1,42),(1,59),(1,60),(1,61),(1,80),(1,81),(3,81),(1,82),(16,82),(1,83),(1,84),(3,84),(16,84),(1,85),(1,86),(1,87),(1,88),(3,88),(1,89),(16,89),(1,90),(3,90),(1,91),(16,91),(1,92),(3,92),(1,93),(1,94),(3,94),(1,95),(16,95),(1,96),(3,96),(1,97),(16,97),(1,98),(1,105),(16,105),(1,106),(1,107),(1,108),(1,109),(1,110),(1,111),(1,112),(16,112),(1,113),(1,114),(1,115),(16,115),(1,116),(1,117),(1,118),(1,119),(16,119),(1,120),(16,120),(1,121),(1,122),(3,122),(16,122),(1,123),(16,123);
/*!40000 ALTER TABLE `role_permissions` ENABLE KEYS */;
UNLOCK TABLES;

LOCK TABLES `currencies` WRITE;
/*!40000 ALTER TABLE `currencies` DISABLE KEYS */;
INSERT INTO `currencies` (`currency_id`, `code`, `name`, `symbol`, `exchange_rate`, `is_default`, `is_active`, `created_at`) VALUES (1,'TSH','Tanzanian Shilling','Tsh',1.000000,1,1,'2026-04-25 17:24:25'),(2,'USD','US Dollar','$',0.000380,0,1,'2026-04-25 17:24:25');
/*!40000 ALTER TABLE `currencies` ENABLE KEYS */;
UNLOCK TABLES;

LOCK TABLES `tax_rates` WRITE;
/*!40000 ALTER TABLE `tax_rates` DISABLE KEYS */;
INSERT INTO `tax_rates` (`tax_id`, `name`, `rate`, `is_default`, `is_active`, `created_at`) VALUES (1,'No Tax',0.00,1,1,'2026-04-23 19:46:57'),(2,'GST 5%',5.00,0,1,'2026-04-23 19:46:57'),(3,'GST 12%',12.00,0,1,'2026-04-23 19:46:57'),(4,'GST 18%',18.00,0,1,'2026-04-23 19:46:57'),(5,'VAT 15%',15.00,0,1,'2026-04-23 19:46:57');
/*!40000 ALTER TABLE `tax_rates` ENABLE KEYS */;
UNLOCK TABLES;

LOCK TABLES `dropdown_options` WRITE;
/*!40000 ALTER TABLE `dropdown_options` DISABLE KEYS */;
INSERT INTO `dropdown_options` (`option_id`, `dropdown_type`, `option_value`, `display_order`, `is_active`, `created_at`) VALUES (1,'payment_method','Offline Cash',10,1,'2026-04-25 16:24:57'),(7,'payment_method','Selecom',3,1,'2026-04-25 20:02:26');
/*!40000 ALTER TABLE `dropdown_options` ENABLE KEYS */;
UNLOCK TABLES;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Non-secret application defaults
INSERT INTO `system_settings` (`setting_key`, `setting_value`) VALUES
  ('allow_user_profile_uploads', '1'),
  ('auto_translate_enabled', '1'),
  ('company_name', 'Lipa Pole'),
  ('copyright_text', '&copy; 2026 ak23studiokits. All rights reserved.'),
  ('currency', 'Tsh'),
  ('date_format', 'MM/DD/YYYY'),
  ('default_language', 'sw'),
  ('maintenance_mode', '0'),
  ('notification_days_before', '30,15,7,3,1,0'),
  ('selcom_base_url', 'https://apigw.selcommobile.com/v1'),
  ('selcomBaseUrl', 'https://apigw.selcommobile.com/v1'),
  ('show_forgot_password', '1'),
  ('site_name', 'Lipa Pole'),
  ('timezone', 'Africa/Dar_es_Salaam')
ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`);

SET FOREIGN_KEY_CHECKS=1;
