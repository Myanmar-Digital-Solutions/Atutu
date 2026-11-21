-- =====================================================================
-- Atutu Enterprise Business Suite — DATABASE_SCHEMA.sql (MySQL 8)
-- Generated mechanically from database/migrations (full set, 431 tables)
-- against MySQL 8 via mysqldump --no-data. The migrations are the
-- executable source of truth; this file is the review mirror.
-- Tenant rule: tenant-owned tables carry workspace_id FK
-- suite_workspaces(id) ON DELETE CASCADE. Money: BIGINT minor units +
-- currency char(3); Ks is a display symbol (MMK 1:1); ATT is the rail.
-- =====================================================================

-- MySQL dump 10.13  Distrib 8.4.9, for Win64 (x86_64)
--
-- Host: 127.0.0.1    Database: atuutu_ebs_schema
-- ------------------------------------------------------
-- Server version	5.5.5-10.11.16-MariaDB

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

--
-- Table structure for table `accounting_accounts`
--

DROP TABLE IF EXISTS `accounting_accounts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `accounting_accounts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `code` varchar(16) NOT NULL,
  `name` varchar(160) NOT NULL,
  `type` varchar(20) NOT NULL,
  `subtype` varchar(40) DEFAULT NULL,
  `normal_balance` varchar(6) NOT NULL DEFAULT 'debit',
  `parent_id` bigint(20) unsigned DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `is_system` tinyint(1) NOT NULL DEFAULT 0,
  `is_archived` tinyint(1) NOT NULL DEFAULT 0,
  `description` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `accounting_accounts_workspace_id_code_unique` (`workspace_id`,`code`),
  KEY `accounting_accounts_parent_id_foreign` (`parent_id`),
  KEY `accounting_accounts_workspace_id_type_index` (`workspace_id`,`type`),
  KEY `accounting_accounts_workspace_id_subtype_index` (`workspace_id`,`subtype`),
  CONSTRAINT `accounting_accounts_parent_id_foreign` FOREIGN KEY (`parent_id`) REFERENCES `accounting_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_accounts_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `accounting_bank_accounts`
--

DROP TABLE IF EXISTS `accounting_bank_accounts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `accounting_bank_accounts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `name` varchar(120) NOT NULL,
  `bank_name` varchar(120) DEFAULT NULL,
  `account_number` varchar(60) DEFAULT NULL,
  `kind` varchar(20) NOT NULL DEFAULT 'bank',
  `account_id` bigint(20) unsigned DEFAULT NULL,
  `wallet_user_id` bigint(20) unsigned DEFAULT NULL,
  `opening_balance` bigint(20) NOT NULL DEFAULT 0,
  `opening_balance_on` date DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `accounting_bank_accounts_workspace_id_name_unique` (`workspace_id`,`name`),
  KEY `accounting_bank_accounts_account_id_foreign` (`account_id`),
  KEY `accounting_bank_accounts_wallet_user_id_foreign` (`wallet_user_id`),
  KEY `accounting_bank_accounts_workspace_id_kind_index` (`workspace_id`,`kind`),
  CONSTRAINT `accounting_bank_accounts_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounting_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_bank_accounts_wallet_user_id_foreign` FOREIGN KEY (`wallet_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_bank_accounts_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `accounting_bank_rules`
--

DROP TABLE IF EXISTS `accounting_bank_rules`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `accounting_bank_rules` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `name` varchar(120) NOT NULL,
  `bank_account_id` bigint(20) unsigned DEFAULT NULL,
  `match_all` tinyint(1) NOT NULL DEFAULT 1,
  `conditions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`conditions`)),
  `action` varchar(24) NOT NULL,
  `account_id` bigint(20) unsigned DEFAULT NULL,
  `party_id` bigint(20) unsigned DEFAULT NULL,
  `priority` int(10) unsigned NOT NULL DEFAULT 100,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `applied_count` int(10) unsigned NOT NULL DEFAULT 0,
  `last_applied_at` timestamp NULL DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `accounting_bank_rules_workspace_id_name_unique` (`workspace_id`,`name`),
  KEY `accounting_bank_rules_bank_account_id_foreign` (`bank_account_id`),
  KEY `accounting_bank_rules_account_id_foreign` (`account_id`),
  KEY `accounting_bank_rules_party_id_foreign` (`party_id`),
  KEY `accounting_bank_rules_created_by_foreign` (`created_by`),
  KEY `accounting_bank_rules_workspace_id_is_active_priority_index` (`workspace_id`,`is_active`,`priority`),
  CONSTRAINT `accounting_bank_rules_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounting_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_bank_rules_bank_account_id_foreign` FOREIGN KEY (`bank_account_id`) REFERENCES `accounting_bank_accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `accounting_bank_rules_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_bank_rules_party_id_foreign` FOREIGN KEY (`party_id`) REFERENCES `accounting_parties` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_bank_rules_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `accounting_bank_transactions`
--

DROP TABLE IF EXISTS `accounting_bank_transactions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `accounting_bank_transactions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `bank_account_id` bigint(20) unsigned NOT NULL,
  `occurred_on` date NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `reference` varchar(80) DEFAULT NULL,
  `amount` bigint(20) NOT NULL DEFAULT 0,
  `source` varchar(20) NOT NULL DEFAULT 'statement',
  `external_id` varchar(80) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'uncleared',
  `matched_document_id` bigint(20) unsigned DEFAULT NULL,
  `matched_party_id` bigint(20) unsigned DEFAULT NULL,
  `rule_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `accounting_bank_transactions_bank_account_id_external_id_unique` (`bank_account_id`,`external_id`),
  KEY `accounting_bank_transactions_matched_document_id_foreign` (`matched_document_id`),
  KEY `accounting_bank_transactions_matched_party_id_foreign` (`matched_party_id`),
  KEY `accounting_bank_txn_workspace_status_date_index` (`workspace_id`,`status`,`occurred_on`),
  KEY `accounting_bank_transactions_bank_account_id_occurred_on_index` (`bank_account_id`,`occurred_on`),
  KEY `accounting_bank_transactions_rule_id_foreign` (`rule_id`),
  CONSTRAINT `accounting_bank_transactions_bank_account_id_foreign` FOREIGN KEY (`bank_account_id`) REFERENCES `accounting_bank_accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `accounting_bank_transactions_matched_document_id_foreign` FOREIGN KEY (`matched_document_id`) REFERENCES `accounting_documents` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_bank_transactions_matched_party_id_foreign` FOREIGN KEY (`matched_party_id`) REFERENCES `accounting_parties` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_bank_transactions_rule_id_foreign` FOREIGN KEY (`rule_id`) REFERENCES `accounting_bank_rules` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_bank_transactions_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `accounting_document_items`
--

DROP TABLE IF EXISTS `accounting_document_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `accounting_document_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `document_id` bigint(20) unsigned NOT NULL,
  `item_id` bigint(20) unsigned DEFAULT NULL,
  `line_no` smallint(5) unsigned NOT NULL DEFAULT 1,
  `description` varchar(255) NOT NULL,
  `unit` varchar(40) DEFAULT NULL,
  `quantity` decimal(12,3) NOT NULL DEFAULT 1.000,
  `received_quantity` decimal(14,3) NOT NULL DEFAULT 0.000,
  `received_on` date DEFAULT NULL,
  `unit_price` bigint(20) NOT NULL DEFAULT 0,
  `tax_rate_id` bigint(20) unsigned DEFAULT NULL,
  `expense_account_id` bigint(20) unsigned DEFAULT NULL,
  `tax_amount` bigint(20) NOT NULL DEFAULT 0,
  `line_total` bigint(20) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `accounting_document_items_item_id_foreign` (`item_id`),
  KEY `accounting_document_items_tax_rate_id_foreign` (`tax_rate_id`),
  KEY `accounting_document_items_expense_account_id_foreign` (`expense_account_id`),
  KEY `accounting_document_items_document_id_line_no_index` (`document_id`,`line_no`),
  CONSTRAINT `accounting_document_items_document_id_foreign` FOREIGN KEY (`document_id`) REFERENCES `accounting_documents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `accounting_document_items_expense_account_id_foreign` FOREIGN KEY (`expense_account_id`) REFERENCES `accounting_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_document_items_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `market_price_items` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_document_items_tax_rate_id_foreign` FOREIGN KEY (`tax_rate_id`) REFERENCES `accounting_tax_rates` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `accounting_documents`
--

DROP TABLE IF EXISTS `accounting_documents`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `accounting_documents` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `kind` varchar(20) NOT NULL,
  `direction` varchar(4) NOT NULL DEFAULT 'in',
  `number` varchar(40) NOT NULL,
  `party_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'draft',
  `issue_date` date NOT NULL,
  `due_date` date DEFAULT NULL,
  `expected_on` date DEFAULT NULL,
  `reference` varchar(80) DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `subtotal` bigint(20) NOT NULL DEFAULT 0,
  `discount` bigint(20) NOT NULL DEFAULT 0,
  `tax_total` bigint(20) NOT NULL DEFAULT 0,
  `grand_total` bigint(20) NOT NULL DEFAULT 0,
  `amount_paid` bigint(20) NOT NULL DEFAULT 0,
  `balance` bigint(20) NOT NULL DEFAULT 0,
  `notes` text DEFAULT NULL,
  `journal_id` bigint(20) unsigned DEFAULT NULL,
  `reverses_document_id` bigint(20) unsigned DEFAULT NULL,
  `converted_from_document_id` bigint(20) unsigned DEFAULT NULL,
  `converted_document_id` bigint(20) unsigned DEFAULT NULL,
  `converted_at` timestamp NULL DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `mailed_at` timestamp NULL DEFAULT NULL,
  `voided_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `accounting_documents_workspace_id_kind_number_unique` (`workspace_id`,`kind`,`number`),
  KEY `accounting_documents_journal_id_foreign` (`journal_id`),
  KEY `accounting_documents_reverses_document_id_foreign` (`reverses_document_id`),
  KEY `accounting_documents_created_by_foreign` (`created_by`),
  KEY `accounting_documents_workspace_id_kind_status_index` (`workspace_id`,`kind`,`status`),
  KEY `accounting_documents_workspace_id_due_date_index` (`workspace_id`,`due_date`),
  KEY `accounting_documents_party_id_status_index` (`party_id`,`status`),
  KEY `accounting_documents_converted_from_document_id_foreign` (`converted_from_document_id`),
  KEY `accounting_documents_converted_document_id_foreign` (`converted_document_id`),
  CONSTRAINT `accounting_documents_converted_document_id_foreign` FOREIGN KEY (`converted_document_id`) REFERENCES `accounting_documents` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_documents_converted_from_document_id_foreign` FOREIGN KEY (`converted_from_document_id`) REFERENCES `accounting_documents` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_documents_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_documents_journal_id_foreign` FOREIGN KEY (`journal_id`) REFERENCES `accounting_journals` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_documents_party_id_foreign` FOREIGN KEY (`party_id`) REFERENCES `accounting_parties` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_documents_reverses_document_id_foreign` FOREIGN KEY (`reverses_document_id`) REFERENCES `accounting_documents` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_documents_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `accounting_journal_lines`
--

DROP TABLE IF EXISTS `accounting_journal_lines`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `accounting_journal_lines` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `journal_id` bigint(20) unsigned NOT NULL,
  `account_id` bigint(20) unsigned NOT NULL,
  `debit` bigint(20) NOT NULL DEFAULT 0,
  `credit` bigint(20) NOT NULL DEFAULT 0,
  `memo` varchar(255) DEFAULT NULL,
  `party_type` varchar(255) DEFAULT NULL,
  `party_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `accounting_journal_lines_party_type_party_id_index` (`party_type`,`party_id`),
  KEY `accounting_journal_lines_account_id_created_at_index` (`account_id`,`created_at`),
  KEY `accounting_journal_lines_journal_id_account_id_index` (`journal_id`,`account_id`),
  CONSTRAINT `accounting_journal_lines_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounting_accounts` (`id`),
  CONSTRAINT `accounting_journal_lines_journal_id_foreign` FOREIGN KEY (`journal_id`) REFERENCES `accounting_journals` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `accounting_journals`
--

DROP TABLE IF EXISTS `accounting_journals`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `accounting_journals` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `posted_on` date NOT NULL,
  `reference` varchar(60) DEFAULT NULL,
  `memo` varchar(255) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'posted',
  `source` varchar(30) NOT NULL DEFAULT 'manual',
  `source_key` varchar(80) DEFAULT NULL,
  `reverses_journal_id` bigint(20) unsigned DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `posted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `accounting_journals_ws_source_key_unique` (`workspace_id`,`source`,`source_key`),
  KEY `accounting_journals_reverses_journal_id_foreign` (`reverses_journal_id`),
  KEY `accounting_journals_created_by_foreign` (`created_by`),
  KEY `accounting_journals_workspace_id_posted_on_index` (`workspace_id`,`posted_on`),
  KEY `accounting_journals_workspace_id_status_index` (`workspace_id`,`status`),
  CONSTRAINT `accounting_journals_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_journals_reverses_journal_id_foreign` FOREIGN KEY (`reverses_journal_id`) REFERENCES `accounting_journals` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_journals_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `accounting_parties`
--

DROP TABLE IF EXISTS `accounting_parties`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `accounting_parties` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `kind` varchar(20) NOT NULL DEFAULT 'customer',
  `identifier` varchar(60) DEFAULT NULL,
  `name` varchar(160) NOT NULL,
  `company` varchar(160) DEFAULT NULL,
  `tax_registration_number` varchar(60) DEFAULT NULL,
  `phone` text DEFAULT NULL,
  `email` text DEFAULT NULL,
  `address` varchar(300) DEFAULT NULL,
  `city` varchar(80) DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `tax_rate_id` bigint(20) unsigned DEFAULT NULL,
  `terms_days` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `opening_balance` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `notes` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `accounting_parties_workspace_id_identifier_unique` (`workspace_id`,`identifier`),
  KEY `accounting_parties_user_id_foreign` (`user_id`),
  KEY `accounting_parties_workspace_id_kind_status_index` (`workspace_id`,`kind`,`status`),
  KEY `accounting_parties_workspace_id_name_index` (`workspace_id`,`name`),
  KEY `accounting_parties_tax_rate_id_foreign` (`tax_rate_id`),
  CONSTRAINT `accounting_parties_tax_rate_id_foreign` FOREIGN KEY (`tax_rate_id`) REFERENCES `accounting_tax_rates` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_parties_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_parties_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `accounting_payment_allocations`
--

DROP TABLE IF EXISTS `accounting_payment_allocations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `accounting_payment_allocations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `payment_id` bigint(20) unsigned NOT NULL,
  `document_id` bigint(20) unsigned NOT NULL,
  `amount` bigint(20) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `accounting_payment_allocations_payment_id_document_id_unique` (`payment_id`,`document_id`),
  KEY `accounting_payment_allocations_document_id_index` (`document_id`),
  CONSTRAINT `accounting_payment_allocations_document_id_foreign` FOREIGN KEY (`document_id`) REFERENCES `accounting_documents` (`id`) ON DELETE CASCADE,
  CONSTRAINT `accounting_payment_allocations_payment_id_foreign` FOREIGN KEY (`payment_id`) REFERENCES `accounting_payments` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `accounting_payments`
--

DROP TABLE IF EXISTS `accounting_payments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `accounting_payments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `kind` varchar(20) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'recorded',
  `party_id` bigint(20) unsigned DEFAULT NULL,
  `number` varchar(40) NOT NULL,
  `amount` bigint(20) NOT NULL DEFAULT 0,
  `paid_on` date NOT NULL,
  `method` varchar(20) NOT NULL DEFAULT 'bank',
  `reference` varchar(80) DEFAULT NULL,
  `notes` varchar(500) DEFAULT NULL,
  `account_id` bigint(20) unsigned DEFAULT NULL,
  `journal_id` bigint(20) unsigned DEFAULT NULL,
  `bank_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `accounting_payments_workspace_id_kind_number_unique` (`workspace_id`,`kind`,`number`),
  KEY `accounting_payments_account_id_foreign` (`account_id`),
  KEY `accounting_payments_journal_id_foreign` (`journal_id`),
  KEY `accounting_payments_created_by_foreign` (`created_by`),
  KEY `accounting_payments_workspace_id_paid_on_index` (`workspace_id`,`paid_on`),
  KEY `accounting_payments_party_id_kind_index` (`party_id`,`kind`),
  KEY `accounting_payments_bank_transaction_id_index` (`bank_transaction_id`),
  CONSTRAINT `accounting_payments_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounting_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_payments_bank_transaction_id_foreign` FOREIGN KEY (`bank_transaction_id`) REFERENCES `accounting_bank_transactions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_payments_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_payments_journal_id_foreign` FOREIGN KEY (`journal_id`) REFERENCES `accounting_journals` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_payments_party_id_foreign` FOREIGN KEY (`party_id`) REFERENCES `accounting_parties` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_payments_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `accounting_portal_links`
--

DROP TABLE IF EXISTS `accounting_portal_links`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `accounting_portal_links` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `party_id` bigint(20) unsigned NOT NULL,
  `label` varchar(120) DEFAULT NULL,
  `token_hash` char(64) NOT NULL,
  `scopes` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`scopes`)),
  `expires_at` timestamp NULL DEFAULT NULL,
  `revoked_at` timestamp NULL DEFAULT NULL,
  `last_seen_at` timestamp NULL DEFAULT NULL,
  `seen_count` int(10) unsigned NOT NULL DEFAULT 0,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `revoked_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `accounting_portal_links_token_hash_unique` (`token_hash`),
  KEY `accounting_portal_links_party_id_foreign` (`party_id`),
  KEY `accounting_portal_links_created_by_foreign` (`created_by`),
  KEY `accounting_portal_links_revoked_by_foreign` (`revoked_by`),
  KEY `accounting_portal_links_workspace_id_party_id_index` (`workspace_id`,`party_id`),
  KEY `accounting_portal_links_workspace_id_revoked_at_index` (`workspace_id`,`revoked_at`),
  CONSTRAINT `accounting_portal_links_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_portal_links_party_id_foreign` FOREIGN KEY (`party_id`) REFERENCES `accounting_parties` (`id`) ON DELETE CASCADE,
  CONSTRAINT `accounting_portal_links_revoked_by_foreign` FOREIGN KEY (`revoked_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_portal_links_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `accounting_recurring_rules`
--

DROP TABLE IF EXISTS `accounting_recurring_rules`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `accounting_recurring_rules` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `document_id` bigint(20) unsigned DEFAULT NULL,
  `name` varchar(120) DEFAULT NULL,
  `frequency` varchar(12) NOT NULL DEFAULT 'monthly',
  `interval` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `start_on` date NOT NULL,
  `next_run_on` date NOT NULL,
  `end_on` date DEFAULT NULL,
  `occurrences_limit` int(10) unsigned DEFAULT NULL,
  `occurrences_run` int(10) unsigned NOT NULL DEFAULT 0,
  `auto_issue` tinyint(1) NOT NULL DEFAULT 1,
  `status` varchar(12) NOT NULL DEFAULT 'active',
  `last_run_on` date DEFAULT NULL,
  `last_document_id` bigint(20) unsigned DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `accounting_recurring_rules_document_id_foreign` (`document_id`),
  KEY `accounting_recurring_rules_last_document_id_foreign` (`last_document_id`),
  KEY `accounting_recurring_rules_created_by_foreign` (`created_by`),
  KEY `accounting_recurring_rules_workspace_id_status_next_run_on_index` (`workspace_id`,`status`,`next_run_on`),
  CONSTRAINT `accounting_recurring_rules_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_recurring_rules_document_id_foreign` FOREIGN KEY (`document_id`) REFERENCES `accounting_documents` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_recurring_rules_last_document_id_foreign` FOREIGN KEY (`last_document_id`) REFERENCES `accounting_documents` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_recurring_rules_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `accounting_tax_periods`
--

DROP TABLE IF EXISTS `accounting_tax_periods`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `accounting_tax_periods` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `start_on` date NOT NULL,
  `end_on` date NOT NULL,
  `output_tax` bigint(20) NOT NULL DEFAULT 0,
  `input_tax` bigint(20) NOT NULL DEFAULT 0,
  `net_due` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'ATT',
  `status` varchar(12) NOT NULL DEFAULT 'open',
  `filed_on` date DEFAULT NULL,
  `filing_reference` varchar(80) DEFAULT NULL,
  `reported_tax` bigint(20) DEFAULT NULL,
  `filings` int(10) unsigned NOT NULL DEFAULT 0,
  `notes` varchar(500) DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `filed_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `accounting_tax_periods_workspace_id_start_on_end_on_unique` (`workspace_id`,`start_on`,`end_on`),
  KEY `accounting_tax_periods_created_by_foreign` (`created_by`),
  KEY `accounting_tax_periods_filed_by_foreign` (`filed_by`),
  KEY `accounting_tax_periods_workspace_id_status_end_on_index` (`workspace_id`,`status`,`end_on`),
  CONSTRAINT `accounting_tax_periods_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_tax_periods_filed_by_foreign` FOREIGN KEY (`filed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_tax_periods_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `accounting_tax_rates`
--

DROP TABLE IF EXISTS `accounting_tax_rates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `accounting_tax_rates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `name` varchar(60) NOT NULL,
  `rate_percent` decimal(7,3) NOT NULL DEFAULT 0.000,
  `applies_to` varchar(20) NOT NULL DEFAULT 'both',
  `account_id` bigint(20) unsigned DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `accounting_tax_rates_workspace_id_name_unique` (`workspace_id`,`name`),
  KEY `accounting_tax_rates_account_id_foreign` (`account_id`),
  CONSTRAINT `accounting_tax_rates_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounting_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `accounting_tax_rates_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `ad_campaigns`
--

DROP TABLE IF EXISTS `ad_campaigns`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `ad_campaigns` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `slot` varchar(30) NOT NULL DEFAULT 'mini_apps',
  `size` varchar(10) NOT NULL DEFAULT '300x30',
  `headline` varchar(60) NOT NULL,
  `tagline` varchar(100) DEFAULT NULL,
  `image_path` varchar(255) DEFAULT NULL,
  `link_url` varchar(2048) NOT NULL,
  `duration_days` smallint(5) unsigned NOT NULL DEFAULT 7,
  `target_location` varchar(100) DEFAULT NULL,
  `target_audience` varchar(20) NOT NULL DEFAULT 'everyone',
  `budget` bigint(20) unsigned NOT NULL,
  `cpm` int(10) unsigned NOT NULL,
  `spent` bigint(20) unsigned NOT NULL DEFAULT 0,
  `impressions_count` bigint(20) unsigned NOT NULL DEFAULT 0,
  `reach_count` bigint(20) unsigned NOT NULL DEFAULT 0,
  `clicks_count` bigint(20) unsigned NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `starts_at` timestamp NULL DEFAULT NULL,
  `ends_at` timestamp NULL DEFAULT NULL,
  `paused_at` timestamp NULL DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `reviewed_by` bigint(20) unsigned DEFAULT NULL,
  `review_note` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ad_campaigns_slot_status_starts_at_ends_at_index` (`slot`,`status`,`starts_at`,`ends_at`),
  KEY `ad_campaigns_user_id_status_index` (`user_id`,`status`),
  KEY `ad_campaigns_status_impressions_count_index` (`status`,`impressions_count`),
  KEY `ad_campaigns_reviewed_by_foreign` (`reviewed_by`),
  KEY `ad_campaigns_status_ends_at_index` (`status`,`ends_at`),
  CONSTRAINT `ad_campaigns_reviewed_by_foreign` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `ad_campaigns_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `ad_daily_metrics`
--

DROP TABLE IF EXISTS `ad_daily_metrics`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `ad_daily_metrics` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ad_campaign_id` bigint(20) unsigned NOT NULL,
  `day` date NOT NULL,
  `impressions` bigint(20) unsigned NOT NULL DEFAULT 0,
  `reach` bigint(20) unsigned NOT NULL DEFAULT 0,
  `clicks` bigint(20) unsigned NOT NULL DEFAULT 0,
  `spend` bigint(20) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ad_daily_metrics_ad_campaign_id_day_unique` (`ad_campaign_id`,`day`),
  KEY `ad_daily_metrics_day_index` (`day`),
  CONSTRAINT `ad_daily_metrics_ad_campaign_id_foreign` FOREIGN KEY (`ad_campaign_id`) REFERENCES `ad_campaigns` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `ad_viewers`
--

DROP TABLE IF EXISTS `ad_viewers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `ad_viewers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ad_campaign_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `first_seen_at` timestamp NOT NULL,
  `clicked_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ad_viewers_ad_campaign_id_user_id_unique` (`ad_campaign_id`,`user_id`),
  KEY `ad_viewers_user_id_foreign` (`user_id`),
  CONSTRAINT `ad_viewers_ad_campaign_id_foreign` FOREIGN KEY (`ad_campaign_id`) REFERENCES `ad_campaigns` (`id`) ON DELETE CASCADE,
  CONSTRAINT `ad_viewers_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `ai_layout_requests`
--

DROP TABLE IF EXISTS `ai_layout_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `ai_layout_requests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `target` varchar(40) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL DEFAULT 0,
  `status` varchar(16) NOT NULL DEFAULT 'pending',
  `source` varchar(12) NOT NULL DEFAULT 'auto',
  `layout` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`layout`)),
  `error` varchar(255) DEFAULT NULL,
  `driver` varchar(16) DEFAULT NULL,
  `model` varchar(64) DEFAULT NULL,
  `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `applied_at` timestamp NULL DEFAULT NULL,
  `generated_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ai_layout_requests_target_subject_id_unique` (`target`,`subject_id`),
  KEY `ai_layout_requests_status_target_index` (`status`,`target`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `announcements`
--

DROP TABLE IF EXISTS `announcements`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `announcements` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned DEFAULT NULL,
  `scope` varchar(10) NOT NULL DEFAULT 'workspace',
  `audience` varchar(20) NOT NULL DEFAULT 'all',
  `app` varchar(40) DEFAULT NULL,
  `title` varchar(160) NOT NULL,
  `body` text NOT NULL,
  `published_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `announcements_created_by_foreign` (`created_by`),
  KEY `announcements_publish_index` (`scope`,`published_at`),
  KEY `announcements_audience_index` (`workspace_id`,`audience`),
  CONSTRAINT `announcements_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `announcements_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `api_logs`
--

DROP TABLE IF EXISTS `api_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `api_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `request_id` varchar(64) NOT NULL,
  `method` varchar(10) NOT NULL,
  `path` varchar(255) NOT NULL,
  `route` varchar(120) DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `workspace_id` bigint(20) unsigned DEFAULT NULL,
  `status_code` smallint(5) unsigned DEFAULT NULL,
  `duration_ms` int(10) unsigned DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `api_logs_user_id_foreign` (`user_id`),
  KEY `api_logs_request_index` (`request_id`),
  KEY `api_logs_created_index` (`created_at`),
  KEY `api_logs_workspace_index` (`workspace_id`,`created_at`),
  CONSTRAINT `api_logs_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `application_categories`
--

DROP TABLE IF EXISTS `application_categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `application_categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(80) NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` varchar(300) DEFAULT NULL,
  `icon` varchar(60) DEFAULT NULL,
  `color` varchar(9) DEFAULT NULL,
  `position` int(10) unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `application_categories_slug_unique` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `application_favorites`
--

DROP TABLE IF EXISTS `application_favorites`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `application_favorites` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `app` varchar(40) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `application_favorites_pair_unique` (`workspace_id`,`user_id`,`app`),
  KEY `application_favorites_user_id_foreign` (`user_id`),
  CONSTRAINT `application_favorites_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `application_favorites_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `application_modules`
--

DROP TABLE IF EXISTS `application_modules`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `application_modules` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `app` varchar(40) NOT NULL,
  `key` varchar(80) NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` varchar(300) DEFAULT NULL,
  `is_core` tinyint(1) NOT NULL DEFAULT 0,
  `position` int(10) unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `application_modules_key_unique` (`app`,`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `approval_actions`
--

DROP TABLE IF EXISTS `approval_actions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `approval_actions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `approval_id` bigint(20) unsigned NOT NULL,
  `step_id` bigint(20) unsigned DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `action` varchar(20) NOT NULL,
  `note` varchar(500) DEFAULT NULL,
  `acted_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `approval_actions_approval_id_foreign` (`approval_id`),
  KEY `approval_actions_step_id_foreign` (`step_id`),
  KEY `approval_actions_user_id_foreign` (`user_id`),
  CONSTRAINT `approval_actions_approval_id_foreign` FOREIGN KEY (`approval_id`) REFERENCES `approvals` (`id`) ON DELETE CASCADE,
  CONSTRAINT `approval_actions_step_id_foreign` FOREIGN KEY (`step_id`) REFERENCES `approval_steps` (`id`) ON DELETE SET NULL,
  CONSTRAINT `approval_actions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `approval_steps`
--

DROP TABLE IF EXISTS `approval_steps`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `approval_steps` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `approval_id` bigint(20) unsigned NOT NULL,
  `position` int(10) unsigned NOT NULL DEFAULT 1,
  `approver_member_id` bigint(20) unsigned DEFAULT NULL,
  `min_role` varchar(20) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'waiting',
  `decided_by_member_id` bigint(20) unsigned DEFAULT NULL,
  `decided_at` timestamp NULL DEFAULT NULL,
  `note` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `approval_steps_approver_member_id_foreign` (`approver_member_id`),
  KEY `approval_steps_decided_by_member_id_foreign` (`decided_by_member_id`),
  KEY `approval_steps_order_index` (`approval_id`,`position`),
  CONSTRAINT `approval_steps_approval_id_foreign` FOREIGN KEY (`approval_id`) REFERENCES `approvals` (`id`) ON DELETE CASCADE,
  CONSTRAINT `approval_steps_approver_member_id_foreign` FOREIGN KEY (`approver_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `approval_steps_decided_by_member_id_foreign` FOREIGN KEY (`decided_by_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `approvals`
--

DROP TABLE IF EXISTS `approvals`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `approvals` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `app` varchar(40) NOT NULL,
  `subject_type` varchar(40) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `title` varchar(200) NOT NULL,
  `requested_by_member_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `current_step_id` bigint(20) unsigned DEFAULT NULL,
  `requested_at` timestamp NULL DEFAULT NULL,
  `decided_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `approvals_requested_by_member_id_foreign` (`requested_by_member_id`),
  KEY `approvals_subject_index` (`workspace_id`,`app`,`subject_type`,`subject_id`),
  KEY `approvals_status_index` (`workspace_id`,`status`),
  CONSTRAINT `approvals_requested_by_member_id_foreign` FOREIGN KEY (`requested_by_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `approvals_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `areas`
--

DROP TABLE IF EXISTS `areas`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `areas` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `slug` varchar(140) NOT NULL,
  `city` varchar(120) NOT NULL DEFAULT 'Yangon',
  `latitude` decimal(10,7) NOT NULL,
  `longitude` decimal(10,7) NOT NULL,
  `image_url` varchar(500) DEFAULT NULL,
  `position` int(11) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `areas_slug_unique` (`slug`),
  KEY `areas_is_active_position_index` (`is_active`,`position`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `audit_logs`
--

DROP TABLE IF EXISTS `audit_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `audit_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `action` varchar(100) NOT NULL,
  `subject_type` varchar(120) DEFAULT NULL,
  `subject_id` bigint(20) unsigned DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` varchar(500) DEFAULT NULL,
  `request_id` varchar(64) DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `audit_logs_actor_id_foreign` (`actor_id`),
  KEY `audit_logs_subject_type_subject_id_index` (`subject_type`,`subject_id`),
  KEY `audit_logs_action_created_at_index` (`action`,`created_at`),
  KEY `audit_logs_request_id_index` (`request_id`),
  CONSTRAINT `audit_logs_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `award_categories`
--

DROP TABLE IF EXISTS `award_categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `award_categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `award_edition_id` bigint(20) unsigned NOT NULL,
  `slug` varchar(140) NOT NULL,
  `name` varchar(160) NOT NULL,
  `name_myanmar` varchar(160) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `icon` varchar(40) DEFAULT NULL,
  `position` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `max_nominees` tinyint(3) unsigned NOT NULL DEFAULT 10,
  `judging_mode` varchar(20) NOT NULL DEFAULT 'fan_vote',
  `jury_weight_bps` smallint(5) unsigned NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'published',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `award_categories_edition_slug_unique` (`award_edition_id`,`slug`),
  KEY `award_categories_order_index` (`award_edition_id`,`status`,`position`),
  CONSTRAINT `award_categories_award_edition_id_foreign` FOREIGN KEY (`award_edition_id`) REFERENCES `award_editions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `award_editions`
--

DROP TABLE IF EXISTS `award_editions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `award_editions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(160) NOT NULL,
  `title` varchar(160) NOT NULL,
  `title_myanmar` varchar(160) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `year` smallint(5) unsigned NOT NULL,
  `edition_of` varchar(80) DEFAULT NULL,
  `cover_image_url` varchar(500) DEFAULT NULL,
  `booking_event_id` bigint(20) unsigned DEFAULT NULL,
  `host_name` varchar(160) DEFAULT NULL,
  `broadcaster_name` varchar(160) DEFAULT NULL,
  `city` varchar(120) DEFAULT NULL,
  `timezone` varchar(64) NOT NULL DEFAULT 'Asia/Yangon',
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `nomination_starts_at` datetime DEFAULT NULL,
  `nomination_ends_at` datetime DEFAULT NULL,
  `voting_starts_at` datetime DEFAULT NULL,
  `voting_ends_at` datetime DEFAULT NULL,
  `reveal_at` datetime DEFAULT NULL,
  `rules` text DEFAULT NULL,
  `allow_member_nominations` tinyint(1) NOT NULL DEFAULT 0,
  `max_nominations_per_member` smallint(5) unsigned NOT NULL DEFAULT 5,
  `boost_revenue` bigint(20) unsigned NOT NULL DEFAULT 0,
  `settled_at` timestamp NULL DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `award_editions_slug_unique` (`slug`),
  KEY `award_editions_booking_event_id_foreign` (`booking_event_id`),
  KEY `award_editions_created_by_foreign` (`created_by`),
  KEY `award_editions_vote_index` (`status`,`voting_ends_at`),
  KEY `award_editions_year_index` (`status`,`year`),
  CONSTRAINT `award_editions_booking_event_id_foreign` FOREIGN KEY (`booking_event_id`) REFERENCES `booking_events` (`id`) ON DELETE SET NULL,
  CONSTRAINT `award_editions_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `award_jury_scores`
--

DROP TABLE IF EXISTS `award_jury_scores`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `award_jury_scores` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `award_round_id` bigint(20) unsigned NOT NULL,
  `award_nominee_id` bigint(20) unsigned NOT NULL,
  `juror_id` bigint(20) unsigned NOT NULL,
  `score` decimal(6,2) NOT NULL,
  `note` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `award_jury_ballot_unique` (`award_round_id`,`award_nominee_id`,`juror_id`),
  KEY `award_jury_scores_juror_id_foreign` (`juror_id`),
  KEY `award_jury_scores_nominee_index` (`award_nominee_id`),
  CONSTRAINT `award_jury_scores_award_nominee_id_foreign` FOREIGN KEY (`award_nominee_id`) REFERENCES `award_nominees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `award_jury_scores_award_round_id_foreign` FOREIGN KEY (`award_round_id`) REFERENCES `award_rounds` (`id`) ON DELETE CASCADE,
  CONSTRAINT `award_jury_scores_juror_id_foreign` FOREIGN KEY (`juror_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `award_nominees`
--

DROP TABLE IF EXISTS `award_nominees`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `award_nominees` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `award_category_id` bigint(20) unsigned NOT NULL,
  `vendor_id` bigint(20) unsigned DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `name` varchar(160) NOT NULL,
  `name_myanmar` varchar(160) DEFAULT NULL,
  `work_title` varchar(200) DEFAULT NULL,
  `work_url` varchar(500) DEFAULT NULL,
  `representative_name` varchar(160) DEFAULT NULL,
  `bio` text DEFAULT NULL,
  `cover_image_url` varchar(500) DEFAULT NULL,
  `position` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'shortlisted',
  `votes_count` int(10) unsigned NOT NULL DEFAULT 0,
  `nominations_count` int(10) unsigned NOT NULL DEFAULT 0,
  `jury_score` decimal(7,2) NOT NULL DEFAULT 0.00,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `award_nominees_user_id_foreign` (`user_id`),
  KEY `award_nominees_ballot_index` (`award_category_id`,`status`,`position`),
  KEY `award_nominees_vendor_index` (`vendor_id`),
  CONSTRAINT `award_nominees_award_category_id_foreign` FOREIGN KEY (`award_category_id`) REFERENCES `award_categories` (`id`) ON DELETE CASCADE,
  CONSTRAINT `award_nominees_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `award_nominees_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `award_results`
--

DROP TABLE IF EXISTS `award_results`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `award_results` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `award_edition_id` bigint(20) unsigned NOT NULL,
  `award_category_id` bigint(20) unsigned NOT NULL,
  `award_nominee_id` bigint(20) unsigned NOT NULL,
  `award_round_id` bigint(20) unsigned DEFAULT NULL,
  `placement` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `votes_total` int(10) unsigned NOT NULL DEFAULT 0,
  `jury_score` decimal(7,2) NOT NULL DEFAULT 0.00,
  `final_score` decimal(9,2) NOT NULL DEFAULT 0.00,
  `is_winner` tinyint(1) NOT NULL DEFAULT 0,
  `status` varchar(16) NOT NULL DEFAULT 'sealed',
  `sealed_by` bigint(20) unsigned DEFAULT NULL,
  `revealed_by` bigint(20) unsigned DEFAULT NULL,
  `revealed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `award_results_category_nominee_unique` (`award_category_id`,`award_nominee_id`),
  KEY `award_results_award_nominee_id_foreign` (`award_nominee_id`),
  KEY `award_results_award_round_id_foreign` (`award_round_id`),
  KEY `award_results_sealed_by_foreign` (`sealed_by`),
  KEY `award_results_revealed_by_foreign` (`revealed_by`),
  KEY `award_results_reveal_index` (`award_edition_id`,`status`),
  CONSTRAINT `award_results_award_category_id_foreign` FOREIGN KEY (`award_category_id`) REFERENCES `award_categories` (`id`) ON DELETE CASCADE,
  CONSTRAINT `award_results_award_edition_id_foreign` FOREIGN KEY (`award_edition_id`) REFERENCES `award_editions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `award_results_award_nominee_id_foreign` FOREIGN KEY (`award_nominee_id`) REFERENCES `award_nominees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `award_results_award_round_id_foreign` FOREIGN KEY (`award_round_id`) REFERENCES `award_rounds` (`id`) ON DELETE SET NULL,
  CONSTRAINT `award_results_revealed_by_foreign` FOREIGN KEY (`revealed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `award_results_sealed_by_foreign` FOREIGN KEY (`sealed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `award_rounds`
--

DROP TABLE IF EXISTS `award_rounds`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `award_rounds` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `award_edition_id` bigint(20) unsigned NOT NULL,
  `award_category_id` bigint(20) unsigned DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `kind` varchar(20) NOT NULL DEFAULT 'vote',
  `starts_at` datetime NOT NULL,
  `ends_at` datetime DEFAULT NULL,
  `free_votes_per_member` smallint(5) unsigned NOT NULL DEFAULT 1,
  `free_votes_per_day` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `boost_allowed` tinyint(1) NOT NULL DEFAULT 1,
  `max_boost_per_member` smallint(5) unsigned NOT NULL DEFAULT 0,
  `votes_per_att` int(10) unsigned NOT NULL DEFAULT 1,
  `weight_multiplier` smallint(5) unsigned NOT NULL DEFAULT 1,
  `status` varchar(20) NOT NULL DEFAULT 'open',
  `results_locked_at` timestamp NULL DEFAULT NULL,
  `revealed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `award_rounds_kind_index` (`award_edition_id`,`kind`,`status`),
  KEY `award_rounds_category_index` (`award_category_id`,`status`),
  CONSTRAINT `award_rounds_award_category_id_foreign` FOREIGN KEY (`award_category_id`) REFERENCES `award_categories` (`id`) ON DELETE CASCADE,
  CONSTRAINT `award_rounds_award_edition_id_foreign` FOREIGN KEY (`award_edition_id`) REFERENCES `award_editions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `award_votes`
--

DROP TABLE IF EXISTS `award_votes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `award_votes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `award_round_id` bigint(20) unsigned NOT NULL,
  `award_nominee_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `source` varchar(12) NOT NULL DEFAULT 'free',
  `weight` int(10) unsigned NOT NULL DEFAULT 1,
  `amount_paid` bigint(20) unsigned NOT NULL DEFAULT 0,
  `wallet_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `vote_day` date DEFAULT NULL,
  `idempotency_key` varchar(80) DEFAULT NULL,
  `device_label` varchar(80) DEFAULT NULL,
  `ip_hash` varchar(64) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `award_votes_free_allowance_unique` (`award_round_id`,`user_id`,`award_nominee_id`,`source`,`vote_day`),
  UNIQUE KEY `award_votes_idempotency_unique` (`user_id`,`idempotency_key`),
  KEY `award_votes_wallet_transaction_id_foreign` (`wallet_transaction_id`),
  KEY `award_votes_tally_index` (`award_nominee_id`,`source`),
  KEY `award_votes_member_index` (`award_round_id`,`user_id`),
  KEY `award_votes_ip_hash_index` (`ip_hash`),
  CONSTRAINT `award_votes_award_nominee_id_foreign` FOREIGN KEY (`award_nominee_id`) REFERENCES `award_nominees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `award_votes_award_round_id_foreign` FOREIGN KEY (`award_round_id`) REFERENCES `award_rounds` (`id`) ON DELETE CASCADE,
  CONSTRAINT `award_votes_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `award_votes_wallet_transaction_id_foreign` FOREIGN KEY (`wallet_transaction_id`) REFERENCES `wallet_transactions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bill_accounts`
--

DROP TABLE IF EXISTS `bill_accounts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `bill_accounts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `bill_provider_id` bigint(20) unsigned NOT NULL,
  `account_number` varchar(32) NOT NULL,
  `nickname` varchar(80) DEFAULT NULL,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `bill_accounts_user_id_bill_provider_id_account_number_unique` (`user_id`,`bill_provider_id`,`account_number`),
  KEY `bill_accounts_bill_provider_id_foreign` (`bill_provider_id`),
  KEY `bill_accounts_user_id_last_used_at_index` (`user_id`,`last_used_at`),
  CONSTRAINT `bill_accounts_bill_provider_id_foreign` FOREIGN KEY (`bill_provider_id`) REFERENCES `bill_providers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `bill_accounts_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bill_payments`
--

DROP TABLE IF EXISTS `bill_payments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `bill_payments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `reference` varchar(32) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `bill_provider_id` bigint(20) unsigned NOT NULL,
  `bill_product_id` bigint(20) unsigned DEFAULT NULL,
  `bill_account_id` bigint(20) unsigned DEFAULT NULL,
  `kind` varchar(12) NOT NULL,
  `account_number` varchar(32) NOT NULL,
  `customer_name` varchar(120) DEFAULT NULL,
  `amount` bigint(20) NOT NULL,
  `fee` bigint(20) NOT NULL DEFAULT 0,
  `total` bigint(20) NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'ATT',
  `status` varchar(12) NOT NULL DEFAULT 'paid',
  `wallet_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `paid_at` timestamp NULL DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `bill_payments_reference_unique` (`reference`),
  KEY `bill_payments_bill_provider_id_foreign` (`bill_provider_id`),
  KEY `bill_payments_bill_product_id_foreign` (`bill_product_id`),
  KEY `bill_payments_bill_account_id_foreign` (`bill_account_id`),
  KEY `bill_payments_wallet_transaction_id_foreign` (`wallet_transaction_id`),
  KEY `bill_payments_user_id_id_index` (`user_id`,`id`),
  KEY `bill_payments_user_id_bill_provider_id_index` (`user_id`,`bill_provider_id`),
  CONSTRAINT `bill_payments_bill_account_id_foreign` FOREIGN KEY (`bill_account_id`) REFERENCES `bill_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `bill_payments_bill_product_id_foreign` FOREIGN KEY (`bill_product_id`) REFERENCES `bill_products` (`id`) ON DELETE SET NULL,
  CONSTRAINT `bill_payments_bill_provider_id_foreign` FOREIGN KEY (`bill_provider_id`) REFERENCES `bill_providers` (`id`),
  CONSTRAINT `bill_payments_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `bill_payments_wallet_transaction_id_foreign` FOREIGN KEY (`wallet_transaction_id`) REFERENCES `wallet_transactions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bill_products`
--

DROP TABLE IF EXISTS `bill_products`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `bill_products` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `bill_provider_id` bigint(20) unsigned NOT NULL,
  `sku` varchar(60) NOT NULL,
  `name` varchar(120) NOT NULL,
  `type` varchar(12) NOT NULL,
  `amount` bigint(20) NOT NULL,
  `validity_days` smallint(5) unsigned DEFAULT NULL,
  `description` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `bill_products_sku_unique` (`sku`),
  KEY `bill_products_bill_provider_id_type_is_active_index` (`bill_provider_id`,`type`,`is_active`),
  CONSTRAINT `bill_products_bill_provider_id_foreign` FOREIGN KEY (`bill_provider_id`) REFERENCES `bill_providers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bill_providers`
--

DROP TABLE IF EXISTS `bill_providers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `bill_providers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(40) NOT NULL,
  `name` varchar(120) NOT NULL,
  `category` varchar(20) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `icon` varchar(40) NOT NULL DEFAULT 'receipt',
  `color` varchar(7) NOT NULL DEFAULT '#2F7FE0',
  `account_label` varchar(40) NOT NULL DEFAULT 'Account number',
  `account_hint` varchar(160) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `bill_providers_slug_unique` (`slug`),
  KEY `bill_providers_category_is_active_sort_order_index` (`category`,`is_active`,`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_events`
--

DROP TABLE IF EXISTS `booking_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `booking_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(160) NOT NULL,
  `title` varchar(160) NOT NULL,
  `description` text DEFAULT NULL,
  `category` varchar(40) NOT NULL DEFAULT 'other',
  `cover_image_url` varchar(500) DEFAULT NULL,
  `images` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`images`)),
  `venue_name` varchar(160) NOT NULL,
  `address` varchar(255) DEFAULT NULL,
  `city` varchar(120) NOT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `timezone` varchar(64) NOT NULL DEFAULT 'Asia/Yangon',
  `starts_at` datetime NOT NULL,
  `ends_at` datetime DEFAULT NULL,
  `doors_open_at` datetime DEFAULT NULL,
  `organizer_name` varchar(160) NOT NULL,
  `organizer_user_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `sales_start_at` datetime DEFAULT NULL,
  `sales_end_at` datetime DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `age_limit` smallint(5) unsigned NOT NULL DEFAULT 0,
  `terms` text DEFAULT NULL,
  `live_stream_url` varchar(500) DEFAULT NULL,
  `live_stream_kind` varchar(20) DEFAULT NULL,
  `broadcaster_name` varchar(160) DEFAULT NULL,
  `live_starts_at` datetime DEFAULT NULL,
  `live_ends_at` datetime DEFAULT NULL,
  `live_access` varchar(20) NOT NULL DEFAULT 'free',
  `live_chat_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `live_replay_url` varchar(500) DEFAULT NULL,
  `settled_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `booking_events_slug_unique` (`slug`),
  KEY `booking_events_city_starts_at_index` (`city`,`starts_at`),
  KEY `booking_events_status_starts_at_index` (`status`,`starts_at`),
  KEY `booking_events_organizer_user_id_status_index` (`organizer_user_id`,`status`),
  KEY `booking_events_live_window_index` (`status`,`live_starts_at`),
  CONSTRAINT `booking_events_organizer_user_id_foreign` FOREIGN KEY (`organizer_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_properties`
--

DROP TABLE IF EXISTS `booking_properties`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `booking_properties` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(140) NOT NULL,
  `name` varchar(160) NOT NULL,
  `type` varchar(30) NOT NULL DEFAULT 'hotel',
  `description` text DEFAULT NULL,
  `address` varchar(255) NOT NULL,
  `city` varchar(120) NOT NULL,
  `area` varchar(120) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `amenities` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`amenities`)),
  `images` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`images`)),
  `cover_image_url` varchar(500) DEFAULT NULL,
  `check_in_time` varchar(5) NOT NULL DEFAULT '14:00',
  `check_out_time` varchar(5) NOT NULL DEFAULT '12:00',
  `cancellation_policy` varchar(30) NOT NULL DEFAULT 'flexible',
  `cancellation_free_hours` smallint(5) unsigned NOT NULL DEFAULT 24,
  `cancellation_refund_bps` int(10) unsigned NOT NULL DEFAULT 10000,
  `rating_avg` decimal(3,2) NOT NULL DEFAULT 0.00,
  `reviews_count` int(10) unsigned NOT NULL DEFAULT 0,
  `min_price` bigint(20) unsigned NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `provider_user_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `published_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `booking_properties_slug_unique` (`slug`),
  KEY `booking_properties_city_status_index` (`city`,`status`),
  KEY `booking_properties_status_is_featured_index` (`status`,`is_featured`),
  KEY `booking_properties_provider_user_id_status_index` (`provider_user_id`,`status`),
  CONSTRAINT `booking_properties_provider_user_id_foreign` FOREIGN KEY (`provider_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_room_inventory`
--

DROP TABLE IF EXISTS `booking_room_inventory`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `booking_room_inventory` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_room_type_id` bigint(20) unsigned NOT NULL,
  `date` date NOT NULL,
  `total_units` smallint(5) unsigned NOT NULL,
  `booked_units` smallint(5) unsigned NOT NULL DEFAULT 0,
  `price` bigint(20) unsigned DEFAULT NULL,
  `is_closed` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `booking_inventory_room_date_unique` (`booking_room_type_id`,`date`),
  CONSTRAINT `booking_room_inventory_booking_room_type_id_foreign` FOREIGN KEY (`booking_room_type_id`) REFERENCES `booking_room_types` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_room_types`
--

DROP TABLE IF EXISTS `booking_room_types`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `booking_room_types` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_property_id` bigint(20) unsigned NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` text DEFAULT NULL,
  `max_guests` smallint(5) unsigned NOT NULL DEFAULT 2,
  `beds` smallint(5) unsigned NOT NULL DEFAULT 1,
  `size_sqm` smallint(5) unsigned DEFAULT NULL,
  `base_price` bigint(20) unsigned NOT NULL,
  `total_units` smallint(5) unsigned NOT NULL DEFAULT 1,
  `amenities` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`amenities`)),
  `images` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`images`)),
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `position` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `booking_room_types_booking_property_id_is_active_index` (`booking_property_id`,`is_active`),
  CONSTRAINT `booking_room_types_booking_property_id_foreign` FOREIGN KEY (`booking_property_id`) REFERENCES `booking_properties` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_stay_reviews`
--

DROP TABLE IF EXISTS `booking_stay_reviews`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `booking_stay_reviews` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_stay_id` bigint(20) unsigned NOT NULL,
  `booking_property_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `rating` tinyint(3) unsigned NOT NULL,
  `cleanliness` tinyint(3) unsigned DEFAULT NULL,
  `location` tinyint(3) unsigned DEFAULT NULL,
  `service` tinyint(3) unsigned DEFAULT NULL,
  `value` tinyint(3) unsigned DEFAULT NULL,
  `comment` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `booking_stay_reviews_booking_stay_id_unique` (`booking_stay_id`),
  KEY `booking_stay_reviews_booking_property_id_rating_index` (`booking_property_id`,`rating`),
  KEY `booking_stay_reviews_user_id_created_at_index` (`user_id`,`created_at`),
  CONSTRAINT `booking_stay_reviews_booking_property_id_foreign` FOREIGN KEY (`booking_property_id`) REFERENCES `booking_properties` (`id`) ON DELETE CASCADE,
  CONSTRAINT `booking_stay_reviews_booking_stay_id_foreign` FOREIGN KEY (`booking_stay_id`) REFERENCES `booking_stays` (`id`) ON DELETE CASCADE,
  CONSTRAINT `booking_stay_reviews_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_stays`
--

DROP TABLE IF EXISTS `booking_stays`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `booking_stays` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `reference` varchar(40) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `booking_property_id` bigint(20) unsigned NOT NULL,
  `booking_room_type_id` bigint(20) unsigned NOT NULL,
  `provider_user_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'confirmed',
  `payment_status` varchar(20) NOT NULL DEFAULT 'paid',
  `check_in` date NOT NULL,
  `check_out` date NOT NULL,
  `nights` smallint(5) unsigned NOT NULL,
  `rooms` smallint(5) unsigned NOT NULL DEFAULT 1,
  `guests` smallint(5) unsigned NOT NULL DEFAULT 1,
  `guest_name` varchar(120) NOT NULL,
  `guest_phone` varchar(30) DEFAULT NULL,
  `guest_email` varchar(190) DEFAULT NULL,
  `special_requests` text DEFAULT NULL,
  `nightly_rate` bigint(20) unsigned NOT NULL,
  `subtotal` bigint(20) unsigned NOT NULL,
  `taxes` bigint(20) unsigned NOT NULL DEFAULT 0,
  `service_fee` bigint(20) unsigned NOT NULL DEFAULT 0,
  `total` bigint(20) unsigned NOT NULL,
  `currency` varchar(3) NOT NULL,
  `cancellation_policy` varchar(30) NOT NULL,
  `cancellation_free_hours` smallint(5) unsigned NOT NULL DEFAULT 24,
  `cancellation_refund_bps` int(10) unsigned NOT NULL DEFAULT 10000,
  `refund_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `cancelled_by` bigint(20) unsigned DEFAULT NULL,
  `cancel_reason` varchar(300) DEFAULT NULL,
  `checked_in_at` timestamp NULL DEFAULT NULL,
  `checked_out_at` timestamp NULL DEFAULT NULL,
  `settled_at` timestamp NULL DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `booking_stays_reference_unique` (`reference`),
  KEY `booking_stays_booking_room_type_id_foreign` (`booking_room_type_id`),
  KEY `booking_stays_cancelled_by_foreign` (`cancelled_by`),
  KEY `booking_stays_user_id_status_index` (`user_id`,`status`),
  KEY `booking_stays_booking_property_id_check_in_index` (`booking_property_id`,`check_in`),
  KEY `booking_stays_status_check_out_index` (`status`,`check_out`),
  KEY `booking_stays_provider_user_id_status_index` (`provider_user_id`,`status`),
  CONSTRAINT `booking_stays_booking_property_id_foreign` FOREIGN KEY (`booking_property_id`) REFERENCES `booking_properties` (`id`) ON DELETE CASCADE,
  CONSTRAINT `booking_stays_booking_room_type_id_foreign` FOREIGN KEY (`booking_room_type_id`) REFERENCES `booking_room_types` (`id`) ON DELETE CASCADE,
  CONSTRAINT `booking_stays_cancelled_by_foreign` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `booking_stays_provider_user_id_foreign` FOREIGN KEY (`provider_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `booking_stays_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_ticket_orders`
--

DROP TABLE IF EXISTS `booking_ticket_orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `booking_ticket_orders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `reference` varchar(40) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `booking_event_id` bigint(20) unsigned NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'paid',
  `payment_status` varchar(20) NOT NULL DEFAULT 'paid',
  `subtotal` bigint(20) unsigned NOT NULL,
  `service_fee` bigint(20) unsigned NOT NULL DEFAULT 0,
  `total` bigint(20) unsigned NOT NULL,
  `currency` varchar(3) NOT NULL,
  `refund_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `cancelled_by` bigint(20) unsigned DEFAULT NULL,
  `cancel_reason` varchar(300) DEFAULT NULL,
  `settled_at` timestamp NULL DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `booking_ticket_orders_reference_unique` (`reference`),
  KEY `booking_ticket_orders_cancelled_by_foreign` (`cancelled_by`),
  KEY `booking_ticket_orders_user_id_status_index` (`user_id`,`status`),
  KEY `booking_ticket_orders_booking_event_id_status_index` (`booking_event_id`,`status`),
  CONSTRAINT `booking_ticket_orders_booking_event_id_foreign` FOREIGN KEY (`booking_event_id`) REFERENCES `booking_events` (`id`) ON DELETE CASCADE,
  CONSTRAINT `booking_ticket_orders_cancelled_by_foreign` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `booking_ticket_orders_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_ticket_types`
--

DROP TABLE IF EXISTS `booking_ticket_types`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `booking_ticket_types` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_event_id` bigint(20) unsigned NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` text DEFAULT NULL,
  `price` bigint(20) unsigned NOT NULL,
  `quantity_total` int(10) unsigned NOT NULL,
  `quantity_sold` int(10) unsigned NOT NULL DEFAULT 0,
  `min_per_order` smallint(5) unsigned NOT NULL DEFAULT 1,
  `max_per_order` smallint(5) unsigned NOT NULL DEFAULT 10,
  `section` varchar(80) DEFAULT NULL,
  `sales_start_at` datetime DEFAULT NULL,
  `sales_end_at` datetime DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `position` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `booking_ticket_types_booking_event_id_is_active_index` (`booking_event_id`,`is_active`),
  CONSTRAINT `booking_ticket_types_booking_event_id_foreign` FOREIGN KEY (`booking_event_id`) REFERENCES `booking_events` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `booking_tickets`
--

DROP TABLE IF EXISTS `booking_tickets`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `booking_tickets` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `booking_ticket_order_id` bigint(20) unsigned NOT NULL,
  `booking_ticket_type_id` bigint(20) unsigned NOT NULL,
  `booking_event_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `code` varchar(40) NOT NULL,
  `attendee_name` varchar(120) NOT NULL,
  `attendee_email` varchar(190) DEFAULT NULL,
  `seat` varchar(40) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'valid',
  `checked_in_at` timestamp NULL DEFAULT NULL,
  `checked_in_by` bigint(20) unsigned DEFAULT NULL,
  `issued_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `booking_tickets_code_unique` (`code`),
  KEY `booking_tickets_booking_ticket_order_id_foreign` (`booking_ticket_order_id`),
  KEY `booking_tickets_checked_in_by_foreign` (`checked_in_by`),
  KEY `booking_tickets_booking_event_id_status_index` (`booking_event_id`,`status`),
  KEY `booking_tickets_user_id_status_index` (`user_id`,`status`),
  KEY `booking_tickets_booking_ticket_type_id_status_index` (`booking_ticket_type_id`,`status`),
  CONSTRAINT `booking_tickets_booking_event_id_foreign` FOREIGN KEY (`booking_event_id`) REFERENCES `booking_events` (`id`) ON DELETE CASCADE,
  CONSTRAINT `booking_tickets_booking_ticket_order_id_foreign` FOREIGN KEY (`booking_ticket_order_id`) REFERENCES `booking_ticket_orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `booking_tickets_booking_ticket_type_id_foreign` FOREIGN KEY (`booking_ticket_type_id`) REFERENCES `booking_ticket_types` (`id`) ON DELETE CASCADE,
  CONSTRAINT `booking_tickets_checked_in_by_foreign` FOREIGN KEY (`checked_in_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `booking_tickets_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `bus_routes`
--

DROP TABLE IF EXISTS `bus_routes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `bus_routes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `line_number` varchar(10) NOT NULL,
  `origin` varchar(180) NOT NULL,
  `destination` varchar(180) NOT NULL,
  `fare` int(10) unsigned DEFAULT NULL,
  `service_start` varchar(5) DEFAULT NULL,
  `service_end` varchar(5) DEFAULT NULL,
  `stops` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`stops`)),
  `stop_details` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`stop_details`)),
  `notes` text DEFAULT NULL,
  `position` int(11) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `bus_routes_line_termini_unique` (`line_number`,`origin`,`destination`),
  KEY `bus_routes_is_active_position_index` (`is_active`,`position`),
  KEY `bus_routes_line_number_index` (`line_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `business_addon_purchases`
--

DROP TABLE IF EXISTS `business_addon_purchases`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `business_addon_purchases` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `vendor_id` bigint(20) unsigned NOT NULL,
  `business_addon_id` bigint(20) unsigned NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `price_paid` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `payment_id` bigint(20) unsigned DEFAULT NULL,
  `starts_at` timestamp NULL DEFAULT NULL,
  `ends_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `auto_renew` tinyint(1) NOT NULL DEFAULT 1,
  `renewal_count` int(10) unsigned NOT NULL DEFAULT 0,
  `renewal_failures` int(10) unsigned NOT NULL DEFAULT 0,
  `expiry_reminder_stage` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `renewed_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `business_addon_purchases_user_id_foreign` (`user_id`),
  KEY `business_addon_purchases_business_addon_id_foreign` (`business_addon_id`),
  KEY `business_addon_purchases_payment_id_foreign` (`payment_id`),
  KEY `business_addon_purchases_vendor_id_status_index` (`vendor_id`,`status`),
  KEY `business_addon_purchases_status_ends_at_index` (`status`,`ends_at`),
  KEY `business_addons_renewal_due_idx` (`auto_renew`,`status`,`ends_at`),
  CONSTRAINT `business_addon_purchases_business_addon_id_foreign` FOREIGN KEY (`business_addon_id`) REFERENCES `business_addons` (`id`) ON DELETE CASCADE,
  CONSTRAINT `business_addon_purchases_payment_id_foreign` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `business_addon_purchases_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `business_addon_purchases_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `business_addons`
--

DROP TABLE IF EXISTS `business_addons`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `business_addons` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `slug` varchar(140) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `price` bigint(20) NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `duration_days` int(10) unsigned NOT NULL DEFAULT 30,
  `effect_key` varchar(40) NOT NULL,
  `effect_value` int(11) NOT NULL DEFAULT 1,
  `perks` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`perks`)),
  `position` int(11) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `business_addons_slug_unique` (`slug`),
  KEY `business_addons_is_active_position_index` (`is_active`,`position`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `business_broadcasts`
--

DROP TABLE IF EXISTS `business_broadcasts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `business_broadcasts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `vendor_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `title` varchar(160) NOT NULL,
  `body` varchar(500) NOT NULL,
  `audience_count` int(10) unsigned NOT NULL DEFAULT 0,
  `sent_count` int(10) unsigned NOT NULL DEFAULT 0,
  `sent_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `audience` varchar(20) NOT NULL DEFAULT 'customers',
  `status` varchar(20) NOT NULL DEFAULT 'sent',
  `filters` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`filters`)),
  `scheduled_for` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `failure_reason` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `business_broadcasts_user_id_foreign` (`user_id`),
  KEY `business_broadcasts_vendor_id_id_index` (`vendor_id`,`id`),
  KEY `business_broadcasts_dispatch_idx` (`status`,`scheduled_for`),
  KEY `business_broadcasts_vendor_status_idx` (`vendor_id`,`status`),
  CONSTRAINT `business_broadcasts_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `business_broadcasts_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `business_plans`
--

DROP TABLE IF EXISTS `business_plans`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `business_plans` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `slug` varchar(140) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `price` bigint(20) NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `duration_days` int(10) unsigned NOT NULL DEFAULT 30,
  `max_products` int(10) unsigned DEFAULT NULL,
  `broadcast_monthly_limit` int(10) unsigned NOT NULL DEFAULT 0,
  `verified_badge` tinyint(1) NOT NULL DEFAULT 0,
  `analytics` tinyint(1) NOT NULL DEFAULT 0,
  `channel_slots` int(10) unsigned NOT NULL DEFAULT 0,
  `perks` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`perks`)),
  `position` int(11) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `business_plans_slug_unique` (`slug`),
  KEY `business_plans_is_active_position_index` (`is_active`,`position`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `business_reviews`
--

DROP TABLE IF EXISTS `business_reviews`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `business_reviews` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `business_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `rating` tinyint(3) unsigned NOT NULL,
  `comment` varchar(1000) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `business_reviews_business_id_user_id_unique` (`business_id`,`user_id`),
  KEY `business_reviews_user_id_foreign` (`user_id`),
  KEY `business_reviews_business_id_created_at_index` (`business_id`,`created_at`),
  CONSTRAINT `business_reviews_business_id_foreign` FOREIGN KEY (`business_id`) REFERENCES `businesses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `business_reviews_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `business_subscriptions`
--

DROP TABLE IF EXISTS `business_subscriptions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `business_subscriptions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `vendor_id` bigint(20) unsigned NOT NULL,
  `business_plan_id` bigint(20) unsigned NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `price_paid` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `payment_id` bigint(20) unsigned DEFAULT NULL,
  `starts_at` timestamp NULL DEFAULT NULL,
  `ends_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `auto_renew` tinyint(1) NOT NULL DEFAULT 1,
  `renewal_count` int(10) unsigned NOT NULL DEFAULT 0,
  `renewal_failures` int(10) unsigned NOT NULL DEFAULT 0,
  `expiry_reminder_stage` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `proration_credit` bigint(20) NOT NULL DEFAULT 0,
  `renewed_from_id` bigint(20) unsigned DEFAULT NULL,
  `renewed_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `business_subscriptions_user_id_foreign` (`user_id`),
  KEY `business_subscriptions_business_plan_id_foreign` (`business_plan_id`),
  KEY `business_subscriptions_payment_id_foreign` (`payment_id`),
  KEY `business_subscriptions_vendor_id_status_index` (`vendor_id`,`status`),
  KEY `business_subscriptions_status_ends_at_index` (`status`,`ends_at`),
  KEY `business_subscriptions_renewed_from_id_foreign` (`renewed_from_id`),
  KEY `business_subs_renewal_due_idx` (`auto_renew`,`status`,`ends_at`),
  CONSTRAINT `business_subscriptions_business_plan_id_foreign` FOREIGN KEY (`business_plan_id`) REFERENCES `business_plans` (`id`) ON DELETE CASCADE,
  CONSTRAINT `business_subscriptions_payment_id_foreign` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `business_subscriptions_renewed_from_id_foreign` FOREIGN KEY (`renewed_from_id`) REFERENCES `business_subscriptions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `business_subscriptions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `business_subscriptions_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `business_vendor`
--

DROP TABLE IF EXISTS `business_vendor`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `business_vendor` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `business_id` bigint(20) unsigned NOT NULL,
  `vendor_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `business_vendor_business_id_vendor_id_unique` (`business_id`,`vendor_id`),
  KEY `business_vendor_vendor_id_foreign` (`vendor_id`),
  CONSTRAINT `business_vendor_business_id_foreign` FOREIGN KEY (`business_id`) REFERENCES `businesses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `business_vendor_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `businesses`
--

DROP TABLE IF EXISTS `businesses`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `businesses` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(160) NOT NULL,
  `name_local` varchar(160) DEFAULT NULL,
  `slug` varchar(180) NOT NULL,
  `category` varchar(40) NOT NULL DEFAULT 'other',
  `subcategory` varchar(60) DEFAULT NULL,
  `business_type` varchar(40) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `phone` varchar(40) DEFAULT NULL,
  `email` varchar(120) DEFAULT NULL,
  `secondary_phone` varchar(32) DEFAULT NULL,
  `whatsapp` varchar(64) DEFAULT NULL,
  `line_id` varchar(64) DEFAULT NULL,
  `contact_note` varchar(160) DEFAULT NULL,
  `facebook_url` varchar(255) DEFAULT NULL,
  `instagram_url` varchar(255) DEFAULT NULL,
  `tiktok_url` varchar(255) DEFAULT NULL,
  `telegram_url` varchar(255) DEFAULT NULL,
  `website_url` varchar(500) DEFAULT NULL,
  `booking_url` varchar(255) DEFAULT NULL,
  `menu_url` varchar(255) DEFAULT NULL,
  `order_url` varchar(255) DEFAULT NULL,
  `video_url` varchar(255) DEFAULT NULL,
  `virtual_tour_url` varchar(255) DEFAULT NULL,
  `address` varchar(300) DEFAULT NULL,
  `landmark` varchar(160) DEFAULT NULL,
  `plus_code` varchar(32) DEFAULT NULL,
  `directions_note` varchar(255) DEFAULT NULL,
  `parking_note` varchar(255) DEFAULT NULL,
  `area_id` bigint(20) unsigned DEFAULT NULL,
  `dining_venue_id` bigint(20) unsigned DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `logo_url` varchar(500) DEFAULT NULL,
  `cover_url` varchar(500) DEFAULT NULL,
  `photos` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`photos`)),
  `menu_images` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`menu_images`)),
  `page_layout` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`page_layout`)),
  `rating` decimal(2,1) NOT NULL DEFAULT 0.0,
  `price_level` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `timezone` varchar(64) DEFAULT NULL,
  `price_range_max` bigint(20) unsigned DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `average_cost` int(10) unsigned DEFAULT NULL,
  `price_note` varchar(160) DEFAULT NULL,
  `payment_note` varchar(255) DEFAULT NULL,
  `cancellation_policy` varchar(255) DEFAULT NULL,
  `dress_code` varchar(40) DEFAULT NULL,
  `noise_level` varchar(20) DEFAULT NULL,
  `smoking_policy` varchar(40) DEFAULT NULL,
  `pet_policy` varchar(40) DEFAULT NULL,
  `languages` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`languages`)),
  `highlights` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`highlights`)),
  `awards` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`awards`)),
  `certifications` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`certifications`)),
  `owner_name` varchar(120) DEFAULT NULL,
  `source_url` varchar(255) DEFAULT NULL,
  `last_verified_at` timestamp NULL DEFAULT NULL,
  `price_range_min` bigint(20) unsigned DEFAULT NULL,
  `established_year` smallint(5) unsigned DEFAULT NULL,
  `seating_capacity` smallint(5) unsigned DEFAULT NULL,
  `rooms_count` smallint(5) unsigned DEFAULT NULL,
  `check_in_time` varchar(5) DEFAULT NULL,
  `check_out_time` varchar(5) DEFAULT NULL,
  `opening_hours` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`opening_hours`)),
  `special_hours` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`special_hours`)),
  `hours_note` varchar(160) DEFAULT NULL,
  `amenities` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`amenities`)),
  `tags` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`tags`)),
  `services` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`services`)),
  `payment_methods` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`payment_methods`)),
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `businesses_slug_unique` (`slug`),
  KEY `businesses_area_id_foreign` (`area_id`),
  KEY `businesses_is_active_category_index` (`is_active`,`category`),
  KEY `businesses_is_active_is_featured_index` (`is_active`,`is_featured`),
  KEY `businesses_latitude_longitude_index` (`latitude`,`longitude`),
  KEY `businesses_taxonomy_idx` (`category`,`subcategory`),
  KEY `businesses_type_idx` (`business_type`),
  KEY `businesses_verified_idx` (`last_verified_at`),
  KEY `businesses_dining_venue_idx` (`dining_venue_id`),
  CONSTRAINT `businesses_area_id_foreign` FOREIGN KEY (`area_id`) REFERENCES `areas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `businesses_dining_venue_id_foreign` FOREIGN KEY (`dining_venue_id`) REFERENCES `dining_venues` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `cache`
--

DROP TABLE IF EXISTS `cache`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cache` (
  `key` varchar(255) NOT NULL,
  `value` mediumtext NOT NULL,
  `expiration` int(11) NOT NULL,
  PRIMARY KEY (`key`),
  KEY `cache_expiration_index` (`expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `cache_locks`
--

DROP TABLE IF EXISTS `cache_locks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cache_locks` (
  `key` varchar(255) NOT NULL,
  `owner` varchar(255) NOT NULL,
  `expiration` int(11) NOT NULL,
  PRIMARY KEY (`key`),
  KEY `cache_locks_expiration_index` (`expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `call_participants`
--

DROP TABLE IF EXISTS `call_participants`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `call_participants` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `call_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'invited',
  `joined_at` timestamp NULL DEFAULT NULL,
  `left_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `call_participants_call_id_user_id_unique` (`call_id`,`user_id`),
  KEY `call_participants_user_id_status_index` (`user_id`,`status`),
  CONSTRAINT `call_participants_call_id_foreign` FOREIGN KEY (`call_id`) REFERENCES `calls` (`id`) ON DELETE CASCADE,
  CONSTRAINT `call_participants_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `calls`
--

DROP TABLE IF EXISTS `calls`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `calls` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `conversation_id` bigint(20) unsigned NOT NULL,
  `type` varchar(8) NOT NULL DEFAULT 'direct',
  `caller_id` bigint(20) unsigned NOT NULL,
  `callee_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'ringing',
  `media` varchar(8) NOT NULL DEFAULT 'audio',
  `ended_reason` varchar(24) DEFAULT NULL,
  `answered_at` timestamp NULL DEFAULT NULL,
  `ended_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `calls_callee_id_status_index` (`callee_id`,`status`),
  KEY `calls_caller_id_status_index` (`caller_id`,`status`),
  KEY `calls_conversation_id_created_at_index` (`conversation_id`,`created_at`),
  KEY `calls_status_index` (`status`),
  CONSTRAINT `calls_callee_id_foreign` FOREIGN KEY (`callee_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `calls_caller_id_foreign` FOREIGN KEY (`caller_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `calls_conversation_id_foreign` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `cart_items`
--

DROP TABLE IF EXISTS `cart_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cart_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `product_variant_id` bigint(20) unsigned DEFAULT NULL,
  `variant_key` varchar(32) NOT NULL DEFAULT '',
  `options` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`options`)),
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `cart_items_user_product_variant_unique` (`user_id`,`product_id`,`variant_key`),
  KEY `cart_items_user_id_index` (`user_id`),
  KEY `cart_items_product_id_index` (`product_id`),
  KEY `cart_items_product_variant_id_foreign` (`product_variant_id`),
  CONSTRAINT `cart_items_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `cart_items_product_variant_id_foreign` FOREIGN KEY (`product_variant_id`) REFERENCES `product_variants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `cart_items_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `cinema_movies`
--

DROP TABLE IF EXISTS `cinema_movies`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cinema_movies` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(160) NOT NULL,
  `title` varchar(160) NOT NULL,
  `synopsis` text DEFAULT NULL,
  `genres` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`genres`)),
  `duration_minutes` smallint(5) unsigned NOT NULL DEFAULT 90,
  `age_rating` varchar(10) NOT NULL DEFAULT 'G',
  `language` varchar(60) DEFAULT NULL,
  `release_date` date DEFAULT NULL,
  `poster_url` varchar(500) DEFAULT NULL,
  `backdrop_url` varchar(500) DEFAULT NULL,
  `trailer_url` varchar(500) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `published_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `cinema_movies_slug_unique` (`slug`),
  KEY `cinema_movies_status_release_date_index` (`status`,`release_date`),
  KEY `cinema_movies_status_is_featured_index` (`status`,`is_featured`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `cinema_orders`
--

DROP TABLE IF EXISTS `cinema_orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cinema_orders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `reference` varchar(40) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `cinema_showtime_id` bigint(20) unsigned NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'paid',
  `payment_status` varchar(20) NOT NULL DEFAULT 'paid',
  `subtotal` bigint(20) unsigned NOT NULL,
  `service_fee` bigint(20) unsigned NOT NULL DEFAULT 0,
  `total` bigint(20) unsigned NOT NULL,
  `currency` varchar(3) NOT NULL,
  `refund_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `cancelled_by` bigint(20) unsigned DEFAULT NULL,
  `cancel_reason` varchar(300) DEFAULT NULL,
  `settled_at` timestamp NULL DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `cinema_orders_reference_unique` (`reference`),
  KEY `cinema_orders_cancelled_by_foreign` (`cancelled_by`),
  KEY `cinema_orders_user_id_status_index` (`user_id`,`status`),
  KEY `cinema_orders_cinema_showtime_id_status_index` (`cinema_showtime_id`,`status`),
  CONSTRAINT `cinema_orders_cancelled_by_foreign` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `cinema_orders_cinema_showtime_id_foreign` FOREIGN KEY (`cinema_showtime_id`) REFERENCES `cinema_showtimes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `cinema_orders_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `cinema_showtime_seats`
--

DROP TABLE IF EXISTS `cinema_showtime_seats`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cinema_showtime_seats` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `cinema_showtime_id` bigint(20) unsigned NOT NULL,
  `seat_code` varchar(20) NOT NULL,
  `row_label` varchar(10) NOT NULL,
  `seat_number` smallint(5) unsigned NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'available',
  `cinema_ticket_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `cinema_showtime_seats_cinema_showtime_id_seat_code_unique` (`cinema_showtime_id`,`seat_code`),
  KEY `cinema_showtime_seats_cinema_showtime_id_status_index` (`cinema_showtime_id`,`status`),
  KEY `cinema_showtime_seats_cinema_ticket_id_index` (`cinema_ticket_id`),
  CONSTRAINT `cinema_showtime_seats_cinema_showtime_id_foreign` FOREIGN KEY (`cinema_showtime_id`) REFERENCES `cinema_showtimes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `cinema_showtimes`
--

DROP TABLE IF EXISTS `cinema_showtimes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cinema_showtimes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `cinema_venue_id` bigint(20) unsigned NOT NULL,
  `cinema_movie_id` bigint(20) unsigned NOT NULL,
  `screen_name` varchar(80) NOT NULL,
  `starts_at` datetime NOT NULL,
  `ends_at` datetime DEFAULT NULL,
  `base_price` bigint(20) unsigned NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `total_seats` int(10) unsigned NOT NULL,
  `seats_sold` int(10) unsigned NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'scheduled',
  `sales_start_at` datetime DEFAULT NULL,
  `sales_end_at` datetime DEFAULT NULL,
  `settled_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `seat_layout` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`seat_layout`)),
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `cancel_reason` varchar(300) DEFAULT NULL,
  `cancelled_by` bigint(20) unsigned DEFAULT NULL,
  `reminder_sent_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `cinema_showtimes_cinema_movie_id_starts_at_index` (`cinema_movie_id`,`starts_at`),
  KEY `cinema_showtimes_cinema_venue_id_starts_at_index` (`cinema_venue_id`,`starts_at`),
  KEY `cinema_showtimes_status_starts_at_index` (`status`,`starts_at`),
  KEY `cinema_showtimes_cancelled_by_foreign` (`cancelled_by`),
  KEY `cinema_showtimes_reminder_sent_at_index` (`reminder_sent_at`),
  CONSTRAINT `cinema_showtimes_cancelled_by_foreign` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `cinema_showtimes_cinema_movie_id_foreign` FOREIGN KEY (`cinema_movie_id`) REFERENCES `cinema_movies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `cinema_showtimes_cinema_venue_id_foreign` FOREIGN KEY (`cinema_venue_id`) REFERENCES `cinema_venues` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `cinema_tickets`
--

DROP TABLE IF EXISTS `cinema_tickets`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cinema_tickets` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `cinema_order_id` bigint(20) unsigned NOT NULL,
  `cinema_showtime_id` bigint(20) unsigned NOT NULL,
  `cinema_movie_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `code` varchar(40) NOT NULL,
  `seat` varchar(40) DEFAULT NULL,
  `attendee_name` varchar(120) NOT NULL,
  `attendee_email` varchar(190) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'valid',
  `checked_in_at` timestamp NULL DEFAULT NULL,
  `checked_in_by` bigint(20) unsigned DEFAULT NULL,
  `issued_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `cinema_seat_id` bigint(20) unsigned DEFAULT NULL,
  `seat_row` varchar(10) DEFAULT NULL,
  `seat_number` smallint(5) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `cinema_tickets_code_unique` (`code`),
  UNIQUE KEY `cinema_tickets_cinema_showtime_id_cinema_seat_id_unique` (`cinema_showtime_id`,`cinema_seat_id`),
  KEY `cinema_tickets_cinema_order_id_foreign` (`cinema_order_id`),
  KEY `cinema_tickets_cinema_movie_id_foreign` (`cinema_movie_id`),
  KEY `cinema_tickets_checked_in_by_foreign` (`checked_in_by`),
  KEY `cinema_tickets_cinema_showtime_id_status_index` (`cinema_showtime_id`,`status`),
  KEY `cinema_tickets_user_id_status_index` (`user_id`,`status`),
  KEY `cinema_tickets_cinema_seat_id_foreign` (`cinema_seat_id`),
  KEY `cinema_tickets_cinema_showtime_id_seat_index` (`cinema_showtime_id`,`seat`),
  CONSTRAINT `cinema_tickets_checked_in_by_foreign` FOREIGN KEY (`checked_in_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `cinema_tickets_cinema_movie_id_foreign` FOREIGN KEY (`cinema_movie_id`) REFERENCES `cinema_movies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `cinema_tickets_cinema_order_id_foreign` FOREIGN KEY (`cinema_order_id`) REFERENCES `cinema_orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `cinema_tickets_cinema_seat_id_foreign` FOREIGN KEY (`cinema_seat_id`) REFERENCES `cinema_showtime_seats` (`id`) ON DELETE SET NULL,
  CONSTRAINT `cinema_tickets_cinema_showtime_id_foreign` FOREIGN KEY (`cinema_showtime_id`) REFERENCES `cinema_showtimes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `cinema_tickets_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `cinema_venues`
--

DROP TABLE IF EXISTS `cinema_venues`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cinema_venues` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(140) NOT NULL,
  `name` varchar(160) NOT NULL,
  `address` varchar(255) NOT NULL,
  `city` varchar(120) NOT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `images` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`images`)),
  `cover_image_url` varchar(500) DEFAULT NULL,
  `screen_count` smallint(5) unsigned NOT NULL DEFAULT 1,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `provider_user_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `published_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `description` text DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `amenities` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`amenities`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `cinema_venues_slug_unique` (`slug`),
  KEY `cinema_venues_city_status_index` (`city`,`status`),
  KEY `cinema_venues_provider_user_id_status_index` (`provider_user_id`,`status`),
  CONSTRAINT `cinema_venues_provider_user_id_foreign` FOREIGN KEY (`provider_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `cinema_waitlist_entries`
--

DROP TABLE IF EXISTS `cinema_waitlist_entries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cinema_waitlist_entries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `cinema_showtime_id` bigint(20) unsigned NOT NULL,
  `quantity` smallint(5) unsigned NOT NULL DEFAULT 1,
  `status` varchar(20) NOT NULL DEFAULT 'waiting',
  `notified_at` timestamp NULL DEFAULT NULL,
  `converted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `cinema_waitlist_entries_cinema_showtime_id_user_id_unique` (`cinema_showtime_id`,`user_id`),
  KEY `cinema_waitlist_entries_cinema_showtime_id_status_index` (`cinema_showtime_id`,`status`),
  KEY `cinema_waitlist_entries_user_id_status_index` (`user_id`,`status`),
  CONSTRAINT `cinema_waitlist_entries_cinema_showtime_id_foreign` FOREIGN KEY (`cinema_showtime_id`) REFERENCES `cinema_showtimes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `cinema_waitlist_entries_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `cinema_watchlist_entries`
--

DROP TABLE IF EXISTS `cinema_watchlist_entries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cinema_watchlist_entries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `cinema_movie_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `cinema_watchlist_entries_user_id_cinema_movie_id_unique` (`user_id`,`cinema_movie_id`),
  KEY `cinema_watchlist_entries_cinema_movie_id_foreign` (`cinema_movie_id`),
  CONSTRAINT `cinema_watchlist_entries_cinema_movie_id_foreign` FOREIGN KEY (`cinema_movie_id`) REFERENCES `cinema_movies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `cinema_watchlist_entries_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `cities`
--

DROP TABLE IF EXISTS `cities`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `cities` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `country_code` char(2) NOT NULL,
  `slug` varchar(80) NOT NULL,
  `name` varchar(120) NOT NULL,
  `native_name` varchar(120) DEFAULT NULL,
  `latitude` decimal(10,7) NOT NULL,
  `longitude` decimal(10,7) NOT NULL,
  `timezone` varchar(64) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `position` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `cities_country_code_slug_unique` (`country_code`,`slug`),
  KEY `cities_country_code_is_active_index` (`country_code`,`is_active`),
  CONSTRAINT `cities_country_code_foreign` FOREIGN KEY (`country_code`) REFERENCES `countries` (`code`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `contacts`
--

DROP TABLE IF EXISTS `contacts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `contacts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `name` varchar(255) DEFAULT NULL,
  `phone` varchar(32) NOT NULL,
  `matched_user_id` bigint(20) unsigned DEFAULT NULL,
  `last_synced_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `contacts_user_id_phone_unique` (`user_id`,`phone`),
  KEY `contacts_phone_index` (`phone`),
  KEY `contacts_matched_user_id_index` (`matched_user_id`),
  CONSTRAINT `contacts_matched_user_id_foreign` FOREIGN KEY (`matched_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `contacts_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `conversation_user`
--

DROP TABLE IF EXISTS `conversation_user`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conversation_user` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `conversation_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `role` varchar(16) NOT NULL DEFAULT 'member',
  `last_read_message_id` bigint(20) unsigned DEFAULT NULL,
  `last_delivered_message_id` bigint(20) unsigned DEFAULT NULL,
  `muted_until` timestamp NULL DEFAULT NULL,
  `archived_at` timestamp NULL DEFAULT NULL,
  `pinned_at` timestamp NULL DEFAULT NULL,
  `draft` text DEFAULT NULL,
  `draft_updated_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `conversation_user_conversation_id_user_id_unique` (`conversation_id`,`user_id`),
  KEY `conversation_user_user_id_index` (`user_id`),
  KEY `conversation_user_user_id_archived_at_index` (`user_id`,`archived_at`),
  CONSTRAINT `conversation_user_conversation_id_foreign` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `conversation_user_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `conversations`
--

DROP TABLE IF EXISTS `conversations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `conversations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `type` varchar(16) NOT NULL DEFAULT 'direct',
  `title` varchar(120) DEFAULT NULL,
  `description` varchar(255) DEFAULT NULL,
  `avatar_url` varchar(2048) DEFAULT NULL,
  `direct_key` varchar(40) DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `last_message_id` bigint(20) unsigned DEFAULT NULL,
  `last_message_at` timestamp NULL DEFAULT NULL,
  `pinned_message_id` bigint(20) unsigned DEFAULT NULL,
  `pinned_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `conversations_direct_key_unique` (`direct_key`),
  KEY `conversations_created_by_foreign` (`created_by`),
  KEY `conversations_last_message_at_index` (`last_message_at`),
  CONSTRAINT `conversations_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `countries`
--

DROP TABLE IF EXISTS `countries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `countries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` char(2) NOT NULL,
  `name` varchar(80) NOT NULL,
  `native_name` varchar(80) DEFAULT NULL,
  `dial_code` varchar(4) NOT NULL,
  `currency_code` char(3) NOT NULL,
  `timezone` varchar(64) NOT NULL,
  `default_locale` varchar(12) NOT NULL,
  `locales` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`locales`)),
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `position` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `countries_code_unique` (`code`),
  KEY `countries_is_active_position_index` (`is_active`,`position`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `coupon_redemptions`
--

DROP TABLE IF EXISTS `coupon_redemptions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `coupon_redemptions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `coupon_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `order_id` bigint(20) unsigned NOT NULL,
  `discount_amount` bigint(20) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `coupon_redemptions_coupon_id_order_id_unique` (`coupon_id`,`order_id`),
  KEY `coupon_redemptions_order_id_foreign` (`order_id`),
  KEY `coupon_redemptions_user_id_index` (`user_id`),
  KEY `coupon_redemptions_coupon_id_user_id_index` (`coupon_id`,`user_id`),
  CONSTRAINT `coupon_redemptions_coupon_id_foreign` FOREIGN KEY (`coupon_id`) REFERENCES `coupons` (`id`) ON DELETE CASCADE,
  CONSTRAINT `coupon_redemptions_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `coupon_redemptions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `coupons`
--

DROP TABLE IF EXISTS `coupons`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `coupons` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(40) NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `issuer` varchar(20) NOT NULL DEFAULT 'platform',
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `type` varchar(20) NOT NULL DEFAULT 'percent',
  `value` bigint(20) NOT NULL,
  `min_subtotal` bigint(20) NOT NULL DEFAULT 0,
  `max_discount` bigint(20) DEFAULT NULL,
  `usage_limit` int(10) unsigned DEFAULT NULL,
  `per_user_limit` int(10) unsigned NOT NULL DEFAULT 1,
  `members_only` tinyint(1) NOT NULL DEFAULT 0,
  `used_count` int(10) unsigned NOT NULL DEFAULT 0,
  `applies_to` varchar(20) NOT NULL DEFAULT 'all',
  `shop_category_id` bigint(20) unsigned DEFAULT NULL,
  `product_id` bigint(20) unsigned DEFAULT NULL,
  `vendor_id` bigint(20) unsigned DEFAULT NULL,
  `starts_at` timestamp NULL DEFAULT NULL,
  `ends_at` timestamp NULL DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `coupons_code_unique` (`code`),
  KEY `coupons_shop_category_id_foreign` (`shop_category_id`),
  KEY `coupons_product_id_foreign` (`product_id`),
  KEY `coupons_vendor_id_foreign` (`vendor_id`),
  KEY `coupons_is_active_starts_at_ends_at_index` (`is_active`,`starts_at`,`ends_at`),
  KEY `coupons_created_by_foreign` (`created_by`),
  KEY `coupons_issuer_vendor_id_is_active_index` (`issuer`,`vendor_id`,`is_active`),
  KEY `coupons_members_only_is_active_index` (`members_only`,`is_active`),
  CONSTRAINT `coupons_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `coupons_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE SET NULL,
  CONSTRAINT `coupons_shop_category_id_foreign` FOREIGN KEY (`shop_category_id`) REFERENCES `shop_categories` (`id`) ON DELETE SET NULL,
  CONSTRAINT `coupons_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `courier_partners`
--

DROP TABLE IF EXISTS `courier_partners`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `courier_partners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `vendor_id` bigint(20) unsigned NOT NULL,
  `name` varchar(80) NOT NULL,
  `tagline` varchar(140) DEFAULT NULL,
  `phone` varchar(32) NOT NULL,
  `color` varchar(9) NOT NULL DEFAULT '#0f766e',
  `base_fee` int(10) unsigned NOT NULL DEFAULT 2500,
  `per_kg` int(10) unsigned NOT NULL DEFAULT 600,
  `per_km` int(10) unsigned NOT NULL DEFAULT 220,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `review_note` varchar(500) DEFAULT NULL,
  `reviewed_by` bigint(20) unsigned DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `courier_partners_user_id_unique` (`user_id`),
  KEY `courier_partners_vendor_id_foreign` (`vendor_id`),
  KEY `courier_partners_reviewed_by_foreign` (`reviewed_by`),
  KEY `courier_partners_status_index` (`status`),
  CONSTRAINT `courier_partners_reviewed_by_foreign` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `courier_partners_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `courier_partners_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `course_certificates`
--

DROP TABLE IF EXISTS `course_certificates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `course_certificates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `course_enrollment_id` bigint(20) unsigned NOT NULL,
  `course_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `issuer_user_id` bigint(20) unsigned DEFAULT NULL,
  `business_id` bigint(20) unsigned DEFAULT NULL,
  `certificate_number` varchar(40) NOT NULL,
  `verification_code` varchar(24) NOT NULL,
  `recipient_name` varchar(160) NOT NULL,
  `course_title` varchar(160) NOT NULL,
  `issuer_name` varchar(160) NOT NULL,
  `issuer_type` varchar(20) NOT NULL DEFAULT 'user',
  `category` varchar(40) DEFAULT NULL,
  `issued_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `revoked_at` timestamp NULL DEFAULT NULL,
  `revoked_by` bigint(20) unsigned DEFAULT NULL,
  `revocation_reason` varchar(300) DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `course_certificates_course_enrollment_id_unique` (`course_enrollment_id`),
  UNIQUE KEY `course_certificates_certificate_number_unique` (`certificate_number`),
  UNIQUE KEY `course_certificates_verification_code_unique` (`verification_code`),
  KEY `course_certificates_issuer_user_id_foreign` (`issuer_user_id`),
  KEY `course_certificates_revoked_by_foreign` (`revoked_by`),
  KEY `course_certificates_user_id_issued_at_index` (`user_id`,`issued_at`),
  KEY `course_certificates_course_id_issued_at_index` (`course_id`,`issued_at`),
  KEY `course_certificates_business_id_issued_at_index` (`business_id`,`issued_at`),
  CONSTRAINT `course_certificates_business_id_foreign` FOREIGN KEY (`business_id`) REFERENCES `businesses` (`id`) ON DELETE SET NULL,
  CONSTRAINT `course_certificates_course_enrollment_id_foreign` FOREIGN KEY (`course_enrollment_id`) REFERENCES `course_enrollments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `course_certificates_course_id_foreign` FOREIGN KEY (`course_id`) REFERENCES `courses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `course_certificates_issuer_user_id_foreign` FOREIGN KEY (`issuer_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `course_certificates_revoked_by_foreign` FOREIGN KEY (`revoked_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `course_certificates_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `course_enrollments`
--

DROP TABLE IF EXISTS `course_enrollments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `course_enrollments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `course_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `payment_id` bigint(20) unsigned DEFAULT NULL,
  `price_paid` bigint(20) unsigned NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `last_lesson_id` bigint(20) unsigned DEFAULT NULL,
  `progress_percent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `enrolled_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `course_enrollments_course_id_user_id_unique` (`course_id`,`user_id`),
  KEY `course_enrollments_payment_id_foreign` (`payment_id`),
  KEY `course_enrollments_last_lesson_id_foreign` (`last_lesson_id`),
  KEY `course_enrollments_user_id_created_at_index` (`user_id`,`created_at`),
  CONSTRAINT `course_enrollments_course_id_foreign` FOREIGN KEY (`course_id`) REFERENCES `courses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `course_enrollments_last_lesson_id_foreign` FOREIGN KEY (`last_lesson_id`) REFERENCES `course_lessons` (`id`) ON DELETE SET NULL,
  CONSTRAINT `course_enrollments_payment_id_foreign` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `course_enrollments_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `course_lesson_progress`
--

DROP TABLE IF EXISTS `course_lesson_progress`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `course_lesson_progress` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `course_enrollment_id` bigint(20) unsigned NOT NULL,
  `course_lesson_id` bigint(20) unsigned NOT NULL,
  `watched_seconds` int(10) unsigned NOT NULL DEFAULT 0,
  `completed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `lesson_progress_unique` (`course_enrollment_id`,`course_lesson_id`),
  KEY `course_lesson_progress_course_lesson_id_foreign` (`course_lesson_id`),
  CONSTRAINT `course_lesson_progress_course_enrollment_id_foreign` FOREIGN KEY (`course_enrollment_id`) REFERENCES `course_enrollments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `course_lesson_progress_course_lesson_id_foreign` FOREIGN KEY (`course_lesson_id`) REFERENCES `course_lessons` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `course_lessons`
--

DROP TABLE IF EXISTS `course_lessons`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `course_lessons` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `course_id` bigint(20) unsigned NOT NULL,
  `course_section_id` bigint(20) unsigned NOT NULL,
  `title` varchar(160) NOT NULL,
  `description` text DEFAULT NULL,
  `video_url` varchar(500) DEFAULT NULL,
  `duration_seconds` int(10) unsigned NOT NULL DEFAULT 0,
  `is_preview` tinyint(1) NOT NULL DEFAULT 0,
  `position` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `course_lessons_course_id_foreign` (`course_id`),
  KEY `course_lessons_course_section_id_position_index` (`course_section_id`,`position`),
  CONSTRAINT `course_lessons_course_id_foreign` FOREIGN KEY (`course_id`) REFERENCES `courses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `course_lessons_course_section_id_foreign` FOREIGN KEY (`course_section_id`) REFERENCES `course_sections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `course_reviews`
--

DROP TABLE IF EXISTS `course_reviews`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `course_reviews` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `course_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `rating` tinyint(3) unsigned NOT NULL,
  `comment` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `course_reviews_course_id_user_id_unique` (`course_id`,`user_id`),
  KEY `course_reviews_user_id_foreign` (`user_id`),
  KEY `course_reviews_course_id_created_at_index` (`course_id`,`created_at`),
  CONSTRAINT `course_reviews_course_id_foreign` FOREIGN KEY (`course_id`) REFERENCES `courses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `course_reviews_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `course_sections`
--

DROP TABLE IF EXISTS `course_sections`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `course_sections` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `course_id` bigint(20) unsigned NOT NULL,
  `title` varchar(160) NOT NULL,
  `position` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `course_sections_course_id_position_index` (`course_id`,`position`),
  CONSTRAINT `course_sections_course_id_foreign` FOREIGN KEY (`course_id`) REFERENCES `courses` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `courses`
--

DROP TABLE IF EXISTS `courses`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `courses` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `business_id` bigint(20) unsigned DEFAULT NULL,
  `title` varchar(160) NOT NULL,
  `slug` varchar(200) NOT NULL,
  `subtitle` varchar(240) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `category` varchar(40) NOT NULL DEFAULT 'other',
  `level` varchar(30) NOT NULL DEFAULT 'all_levels',
  `language` varchar(10) NOT NULL DEFAULT 'en',
  `thumbnail_url` varchar(500) DEFAULT NULL,
  `promo_video_url` varchar(500) DEFAULT NULL,
  `price` bigint(20) unsigned NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `outcomes` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`outcomes`)),
  `requirements` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`requirements`)),
  `audience` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`audience`)),
  `lessons_count` int(10) unsigned NOT NULL DEFAULT 0,
  `total_duration_seconds` int(10) unsigned NOT NULL DEFAULT 0,
  `students_count` int(10) unsigned NOT NULL DEFAULT 0,
  `rating_avg` decimal(3,2) NOT NULL DEFAULT 0.00,
  `reviews_count` int(10) unsigned NOT NULL DEFAULT 0,
  `is_published` tinyint(1) NOT NULL DEFAULT 0,
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `published_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `courses_slug_unique` (`slug`),
  KEY `courses_is_published_category_index` (`is_published`,`category`),
  KEY `courses_is_published_is_featured_index` (`is_published`,`is_featured`),
  KEY `courses_user_id_created_at_index` (`user_id`,`created_at`),
  KEY `courses_business_id_is_published_index` (`business_id`,`is_published`),
  CONSTRAINT `courses_business_id_foreign` FOREIGN KEY (`business_id`) REFERENCES `businesses` (`id`) ON DELETE SET NULL,
  CONSTRAINT `courses_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `crm_activities`
--

DROP TABLE IF EXISTS `crm_activities`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `crm_activities` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `kind` varchar(20) NOT NULL DEFAULT 'task',
  `title` varchar(200) NOT NULL,
  `notes` text DEFAULT NULL,
  `subject_type` varchar(40) DEFAULT NULL,
  `subject_id` bigint(20) unsigned DEFAULT NULL,
  `deal_id` bigint(20) unsigned DEFAULT NULL,
  `lead_id` bigint(20) unsigned DEFAULT NULL,
  `assigned_member_id` bigint(20) unsigned DEFAULT NULL,
  `due_at` datetime DEFAULT NULL,
  `done_at` datetime DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `crm_activities_lead_id_foreign` (`lead_id`),
  KEY `crm_activities_assigned_member_id_foreign` (`assigned_member_id`),
  KEY `crm_activities_created_by_foreign` (`created_by`),
  KEY `crm_activities_workspace_id_kind_done_at_index` (`workspace_id`,`kind`,`done_at`),
  KEY `crm_activities_workspace_id_due_at_index` (`workspace_id`,`due_at`),
  KEY `crm_activities_deal_id_done_at_index` (`deal_id`,`done_at`),
  KEY `crm_activities_subject_index` (`workspace_id`,`subject_type`,`subject_id`),
  CONSTRAINT `crm_activities_assigned_member_id_foreign` FOREIGN KEY (`assigned_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_activities_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_activities_deal_id_foreign` FOREIGN KEY (`deal_id`) REFERENCES `crm_deals` (`id`) ON DELETE CASCADE,
  CONSTRAINT `crm_activities_lead_id_foreign` FOREIGN KEY (`lead_id`) REFERENCES `crm_leads` (`id`) ON DELETE CASCADE,
  CONSTRAINT `crm_activities_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `crm_deals`
--

DROP TABLE IF EXISTS `crm_deals`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `crm_deals` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `name` varchar(160) NOT NULL,
  `pipeline_id` bigint(20) unsigned NOT NULL,
  `stage_id` bigint(20) unsigned NOT NULL,
  `lead_id` bigint(20) unsigned DEFAULT NULL,
  `party_id` bigint(20) unsigned DEFAULT NULL,
  `owner_member_id` bigint(20) unsigned DEFAULT NULL,
  `amount` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `probability` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `expected_close_on` date DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'open',
  `lost_reason` varchar(200) DEFAULT NULL,
  `won_document_id` bigint(20) unsigned DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `closed_at` timestamp NULL DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `crm_deals_pipeline_id_foreign` (`pipeline_id`),
  KEY `crm_deals_lead_id_foreign` (`lead_id`),
  KEY `crm_deals_party_id_foreign` (`party_id`),
  KEY `crm_deals_owner_member_id_foreign` (`owner_member_id`),
  KEY `crm_deals_won_document_id_foreign` (`won_document_id`),
  KEY `crm_deals_created_by_foreign` (`created_by`),
  KEY `crm_deals_workspace_id_status_index` (`workspace_id`,`status`),
  KEY `crm_deals_stage_id_status_index` (`stage_id`,`status`),
  KEY `crm_deals_workspace_id_expected_close_on_index` (`workspace_id`,`expected_close_on`),
  KEY `crm_deals_workspace_id_party_id_index` (`workspace_id`,`party_id`),
  CONSTRAINT `crm_deals_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_deals_lead_id_foreign` FOREIGN KEY (`lead_id`) REFERENCES `crm_leads` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_deals_owner_member_id_foreign` FOREIGN KEY (`owner_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_deals_party_id_foreign` FOREIGN KEY (`party_id`) REFERENCES `accounting_parties` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_deals_pipeline_id_foreign` FOREIGN KEY (`pipeline_id`) REFERENCES `crm_pipelines` (`id`) ON DELETE CASCADE,
  CONSTRAINT `crm_deals_stage_id_foreign` FOREIGN KEY (`stage_id`) REFERENCES `crm_stages` (`id`),
  CONSTRAINT `crm_deals_won_document_id_foreign` FOREIGN KEY (`won_document_id`) REFERENCES `accounting_documents` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_deals_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `crm_lead_conversions`
--

DROP TABLE IF EXISTS `crm_lead_conversions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `crm_lead_conversions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `lead_id` bigint(20) unsigned NOT NULL,
  `party_id` bigint(20) unsigned DEFAULT NULL,
  `deal_id` bigint(20) unsigned DEFAULT NULL,
  `actor_member_id` bigint(20) unsigned DEFAULT NULL,
  `converted_at` timestamp NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `crm_lead_conversions_workspace_lead_unique` (`workspace_id`,`lead_id`),
  KEY `crm_lead_conversions_lead_id_foreign` (`lead_id`),
  KEY `crm_lead_conversions_party_id_foreign` (`party_id`),
  KEY `crm_lead_conversions_deal_id_foreign` (`deal_id`),
  KEY `crm_lead_conversions_actor_member_id_foreign` (`actor_member_id`),
  KEY `crm_lead_conversions_party_index` (`workspace_id`,`party_id`),
  KEY `crm_lead_conversions_time_index` (`workspace_id`,`converted_at`),
  CONSTRAINT `crm_lead_conversions_actor_member_id_foreign` FOREIGN KEY (`actor_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_lead_conversions_deal_id_foreign` FOREIGN KEY (`deal_id`) REFERENCES `crm_deals` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_lead_conversions_lead_id_foreign` FOREIGN KEY (`lead_id`) REFERENCES `crm_leads` (`id`) ON DELETE CASCADE,
  CONSTRAINT `crm_lead_conversions_party_id_foreign` FOREIGN KEY (`party_id`) REFERENCES `accounting_parties` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_lead_conversions_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `crm_lead_history`
--

DROP TABLE IF EXISTS `crm_lead_history`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `crm_lead_history` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `lead_id` bigint(20) unsigned NOT NULL,
  `actor_member_id` bigint(20) unsigned DEFAULT NULL,
  `action` varchar(30) NOT NULL,
  `field` varchar(60) DEFAULT NULL,
  `old_value` varchar(300) DEFAULT NULL,
  `new_value` varchar(300) DEFAULT NULL,
  `notes` varchar(300) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `crm_lead_history_lead_id_foreign` (`lead_id`),
  KEY `crm_lead_history_actor_member_id_foreign` (`actor_member_id`),
  KEY `crm_lead_history_lead_index` (`workspace_id`,`lead_id`,`id`),
  KEY `crm_lead_history_action_time_index` (`workspace_id`,`action`,`created_at`),
  CONSTRAINT `crm_lead_history_actor_member_id_foreign` FOREIGN KEY (`actor_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_lead_history_lead_id_foreign` FOREIGN KEY (`lead_id`) REFERENCES `crm_leads` (`id`) ON DELETE CASCADE,
  CONSTRAINT `crm_lead_history_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `crm_lead_sources`
--

DROP TABLE IF EXISTS `crm_lead_sources`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `crm_lead_sources` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `key` varchar(40) NOT NULL,
  `label` varchar(80) NOT NULL,
  `position` smallint(6) NOT NULL DEFAULT 0,
  `color` varchar(20) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `crm_lead_sources_workspace_key_unique` (`workspace_id`,`key`),
  KEY `crm_lead_sources_active_position_index` (`workspace_id`,`is_active`,`position`),
  CONSTRAINT `crm_lead_sources_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `crm_lead_statuses`
--

DROP TABLE IF EXISTS `crm_lead_statuses`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `crm_lead_statuses` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `key` varchar(40) NOT NULL,
  `label` varchar(80) NOT NULL,
  `position` smallint(6) NOT NULL DEFAULT 0,
  `color` varchar(20) DEFAULT NULL,
  `is_workable` tinyint(1) NOT NULL DEFAULT 1,
  `is_system` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `crm_lead_statuses_workspace_key_unique` (`workspace_id`,`key`),
  KEY `crm_lead_statuses_active_position_index` (`workspace_id`,`is_active`,`position`),
  CONSTRAINT `crm_lead_statuses_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `crm_leads`
--

DROP TABLE IF EXISTS `crm_leads`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `crm_leads` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `number` varchar(20) DEFAULT NULL,
  `name` varchar(160) NOT NULL,
  `first_name` varchar(80) DEFAULT NULL,
  `last_name` varchar(80) DEFAULT NULL,
  `company` varchar(160) DEFAULT NULL,
  `email` varchar(160) DEFAULT NULL,
  `phone` varchar(40) DEFAULT NULL,
  `mobile` varchar(40) DEFAULT NULL,
  `website` varchar(160) DEFAULT NULL,
  `source` varchar(40) NOT NULL DEFAULT 'other',
  `status` varchar(20) NOT NULL DEFAULT 'new',
  `industry` varchar(80) DEFAULT NULL,
  `country` varchar(80) DEFAULT NULL,
  `state` varchar(80) DEFAULT NULL,
  `city` varchar(80) DEFAULT NULL,
  `address` varchar(300) DEFAULT NULL,
  `rating` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `score` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `annual_revenue` bigint(20) NOT NULL DEFAULT 0,
  `employees` int(10) unsigned NOT NULL DEFAULT 0,
  `value` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `notes` text DEFAULT NULL,
  `owner_member_id` bigint(20) unsigned DEFAULT NULL,
  `party_id` bigint(20) unsigned DEFAULT NULL,
  `converted_at` timestamp NULL DEFAULT NULL,
  `qualified_at` timestamp NULL DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `converted_by` bigint(20) unsigned DEFAULT NULL,
  `duplicate_of_lead_id` bigint(20) unsigned DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `crm_leads_workspace_number_unique` (`workspace_id`,`number`),
  KEY `crm_leads_owner_member_id_foreign` (`owner_member_id`),
  KEY `crm_leads_party_id_foreign` (`party_id`),
  KEY `crm_leads_created_by_foreign` (`created_by`),
  KEY `crm_leads_workspace_id_status_index` (`workspace_id`,`status`),
  KEY `crm_leads_workspace_id_source_index` (`workspace_id`,`source`),
  KEY `crm_leads_workspace_id_converted_at_index` (`workspace_id`,`converted_at`),
  KEY `crm_leads_converted_by_foreign` (`converted_by`),
  KEY `crm_leads_duplicate_of_lead_id_foreign` (`duplicate_of_lead_id`),
  KEY `crm_leads_workspace_rating_index` (`workspace_id`,`rating`),
  KEY `crm_leads_workspace_score_index` (`workspace_id`,`score`),
  KEY `crm_leads_workspace_qualified_index` (`workspace_id`,`qualified_at`),
  KEY `crm_leads_workspace_deleted_index` (`workspace_id`,`deleted_at`),
  CONSTRAINT `crm_leads_converted_by_foreign` FOREIGN KEY (`converted_by`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_leads_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_leads_duplicate_of_lead_id_foreign` FOREIGN KEY (`duplicate_of_lead_id`) REFERENCES `crm_leads` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_leads_owner_member_id_foreign` FOREIGN KEY (`owner_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_leads_party_id_foreign` FOREIGN KEY (`party_id`) REFERENCES `accounting_parties` (`id`) ON DELETE SET NULL,
  CONSTRAINT `crm_leads_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `crm_pipelines`
--

DROP TABLE IF EXISTS `crm_pipelines`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `crm_pipelines` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `name` varchar(80) NOT NULL,
  `description` varchar(300) DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `crm_pipelines_workspace_id_name_unique` (`workspace_id`,`name`),
  CONSTRAINT `crm_pipelines_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `crm_stages`
--

DROP TABLE IF EXISTS `crm_stages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `crm_stages` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `pipeline_id` bigint(20) unsigned NOT NULL,
  `name` varchar(80) NOT NULL,
  `position` tinyint(3) unsigned NOT NULL,
  `probability` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `is_won` tinyint(1) NOT NULL DEFAULT 0,
  `is_lost` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `crm_stages_pipeline_id_position_unique` (`pipeline_id`,`position`),
  KEY `crm_stages_pipeline_id_is_won_is_lost_index` (`pipeline_id`,`is_won`,`is_lost`),
  CONSTRAINT `crm_stages_pipeline_id_foreign` FOREIGN KEY (`pipeline_id`) REFERENCES `crm_pipelines` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `currencies`
--

DROP TABLE IF EXISTS `currencies`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `currencies` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` char(3) NOT NULL,
  `name` varchar(255) NOT NULL,
  `symbol` varchar(16) DEFAULT NULL,
  `minor_units` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `position` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `currencies_code_unique` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `data_retention_policies`
--

DROP TABLE IF EXISTS `data_retention_policies`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `data_retention_policies` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned DEFAULT NULL,
  `subject_type` varchar(40) NOT NULL,
  `retain_days` int(10) unsigned NOT NULL,
  `action` varchar(20) NOT NULL DEFAULT 'purge',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `last_run_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `data_retention_policies_lookup_index` (`subject_type`,`is_active`),
  KEY `data_retention_policies_workspace_index` (`workspace_id`),
  CONSTRAINT `data_retention_policies_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `deliveries`
--

DROP TABLE IF EXISTS `deliveries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `deliveries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `courier_partner_id` bigint(20) unsigned DEFAULT NULL,
  `driver_user_id` bigint(20) unsigned DEFAULT NULL,
  `code` varchar(24) NOT NULL,
  `courier` varchar(30) NOT NULL,
  `courier_name` varchar(80) NOT NULL,
  `service` varchar(24) NOT NULL,
  `service_label` varchar(40) NOT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'confirmed',
  `pickup_name` varchar(120) NOT NULL,
  `pickup_phone` varchar(32) NOT NULL,
  `pickup_address` varchar(255) NOT NULL,
  `pickup_lat` decimal(10,7) DEFAULT NULL,
  `pickup_lng` decimal(10,7) DEFAULT NULL,
  `dropoff_name` varchar(120) NOT NULL,
  `dropoff_phone` varchar(32) NOT NULL,
  `dropoff_address` varchar(255) NOT NULL,
  `dropoff_lat` decimal(10,7) DEFAULT NULL,
  `dropoff_lng` decimal(10,7) DEFAULT NULL,
  `parcel_type` varchar(24) NOT NULL,
  `size` varchar(16) NOT NULL,
  `weight_kg` decimal(6,2) NOT NULL DEFAULT 1.00,
  `declared_value` bigint(20) unsigned NOT NULL DEFAULT 0,
  `distance_km` decimal(8,2) NOT NULL DEFAULT 0.00,
  `fee` bigint(20) unsigned NOT NULL,
  `currency` varchar(8) NOT NULL DEFAULT 'MMK',
  `payment_method` varchar(20) NOT NULL DEFAULT 'cash',
  `notes` text DEFAULT NULL,
  `estimated_delivery_at` timestamp NULL DEFAULT NULL,
  `delivered_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `driver_name` varchar(120) DEFAULT NULL,
  `driver_phone` varchar(32) DEFAULT NULL,
  `accepted_at` timestamp NULL DEFAULT NULL,
  `picked_up_at` timestamp NULL DEFAULT NULL,
  `in_transit_at` timestamp NULL DEFAULT NULL,
  `arrived_at` timestamp NULL DEFAULT NULL,
  `delayed_at` timestamp NULL DEFAULT NULL,
  `failed_at` timestamp NULL DEFAULT NULL,
  `failure_reason` varchar(255) DEFAULT NULL,
  `recipient_name` varchar(120) DEFAULT NULL,
  `pod_notes` text DEFAULT NULL,
  `pod_lat` decimal(10,7) DEFAULT NULL,
  `pod_lng` decimal(10,7) DEFAULT NULL,
  `rating` tinyint(3) unsigned DEFAULT NULL,
  `rating_note` varchar(500) DEFAULT NULL,
  `receipt_status` varchar(20) NOT NULL DEFAULT 'pending',
  `rated_at` timestamp NULL DEFAULT NULL,
  `current_lat` decimal(10,7) DEFAULT NULL,
  `current_lng` decimal(10,7) DEFAULT NULL,
  `location_updated_at` timestamp NULL DEFAULT NULL,
  `receipt_condition` varchar(20) DEFAULT NULL,
  `received_by` varchar(120) DEFAULT NULL,
  `receipt_note` text DEFAULT NULL,
  `received_at` timestamp NULL DEFAULT NULL,
  `cod_amount` bigint(20) unsigned DEFAULT NULL,
  `cod_collected_at` timestamp NULL DEFAULT NULL,
  `warehouse_slot_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `deliveries_code_unique` (`code`),
  KEY `deliveries_user_id_status_index` (`user_id`,`status`),
  KEY `deliveries_status_index` (`status`),
  KEY `deliveries_courier_partner_id_status_index` (`courier_partner_id`,`status`),
  KEY `deliveries_driver_user_id_status_index` (`driver_user_id`,`status`),
  KEY `deliveries_warehouse_slot_id_foreign` (`warehouse_slot_id`),
  KEY `deliveries_receipt_status_index` (`receipt_status`),
  CONSTRAINT `deliveries_courier_partner_id_foreign` FOREIGN KEY (`courier_partner_id`) REFERENCES `courier_partners` (`id`) ON DELETE SET NULL,
  CONSTRAINT `deliveries_driver_user_id_foreign` FOREIGN KEY (`driver_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `deliveries_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `deliveries_warehouse_slot_id_foreign` FOREIGN KEY (`warehouse_slot_id`) REFERENCES `warehouse_slots` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `delivery_events`
--

DROP TABLE IF EXISTS `delivery_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `delivery_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `delivery_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(30) NOT NULL,
  `label` varchar(120) NOT NULL,
  `note` text DEFAULT NULL,
  `occurred_at` timestamp NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `client_id` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `delivery_events_client_id_unique` (`client_id`),
  KEY `delivery_events_delivery_id_occurred_at_index` (`delivery_id`,`occurred_at`),
  KEY `delivery_events_user_id_foreign` (`user_id`),
  CONSTRAINT `delivery_events_delivery_id_foreign` FOREIGN KEY (`delivery_id`) REFERENCES `deliveries` (`id`) ON DELETE CASCADE,
  CONSTRAINT `delivery_events_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `delivery_proofs`
--

DROP TABLE IF EXISTS `delivery_proofs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `delivery_proofs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `delivery_id` bigint(20) unsigned NOT NULL,
  `kind` varchar(12) NOT NULL DEFAULT 'photo',
  `path` varchar(255) NOT NULL,
  `mime` varchar(80) NOT NULL,
  `size` bigint(20) unsigned NOT NULL DEFAULT 0,
  `width` int(10) unsigned DEFAULT NULL,
  `height` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `delivery_proofs_delivery_id_index` (`delivery_id`),
  CONSTRAINT `delivery_proofs_delivery_id_foreign` FOREIGN KEY (`delivery_id`) REFERENCES `deliveries` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `delivery_stops`
--

DROP TABLE IF EXISTS `delivery_stops`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `delivery_stops` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `delivery_id` bigint(20) unsigned NOT NULL,
  `position` smallint(5) unsigned NOT NULL,
  `name` varchar(120) DEFAULT NULL,
  `phone` varchar(32) DEFAULT NULL,
  `address` varchar(255) NOT NULL,
  `lat` decimal(10,7) DEFAULT NULL,
  `lng` decimal(10,7) DEFAULT NULL,
  `notes` varchar(500) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `arrived_at` timestamp NULL DEFAULT NULL,
  `departed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `delivery_stops_delivery_id_position_unique` (`delivery_id`,`position`),
  KEY `delivery_stops_delivery_id_status_index` (`delivery_id`,`status`),
  CONSTRAINT `delivery_stops_delivery_id_foreign` FOREIGN KEY (`delivery_id`) REFERENCES `deliveries` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `delivery_track_points`
--

DROP TABLE IF EXISTS `delivery_track_points`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `delivery_track_points` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `delivery_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `latitude` decimal(10,7) NOT NULL,
  `longitude` decimal(10,7) NOT NULL,
  `accuracy` decimal(6,1) DEFAULT NULL,
  `heading` decimal(5,1) DEFAULT NULL,
  `speed_kph` decimal(5,1) DEFAULT NULL,
  `recorded_at` timestamp NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `client_id` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `delivery_track_points_client_id_unique` (`client_id`),
  KEY `delivery_track_points_user_id_foreign` (`user_id`),
  KEY `delivery_track_points_delivery_id_recorded_at_index` (`delivery_id`,`recorded_at`),
  CONSTRAINT `delivery_track_points_delivery_id_foreign` FOREIGN KEY (`delivery_id`) REFERENCES `deliveries` (`id`) ON DELETE CASCADE,
  CONSTRAINT `delivery_track_points_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `desk_threads`
--

DROP TABLE IF EXISTS `desk_threads`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `desk_threads` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `ticket_id` bigint(20) unsigned NOT NULL,
  `kind` varchar(20) NOT NULL DEFAULT 'reply',
  `author_member_id` bigint(20) unsigned DEFAULT NULL,
  `body` text NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `desk_threads_author_member_id_foreign` (`author_member_id`),
  KEY `desk_threads_ticket_id_kind_index` (`ticket_id`,`kind`),
  KEY `desk_threads_workspace_id_created_at_index` (`workspace_id`,`created_at`),
  CONSTRAINT `desk_threads_author_member_id_foreign` FOREIGN KEY (`author_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `desk_threads_ticket_id_foreign` FOREIGN KEY (`ticket_id`) REFERENCES `desk_tickets` (`id`) ON DELETE CASCADE,
  CONSTRAINT `desk_threads_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `desk_tickets`
--

DROP TABLE IF EXISTS `desk_tickets`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `desk_tickets` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `number` varchar(20) NOT NULL,
  `party_id` bigint(20) unsigned NOT NULL,
  `subject` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'open',
  `priority` varchar(20) NOT NULL DEFAULT 'medium',
  `channel` varchar(20) NOT NULL DEFAULT 'web',
  `assignee_member_id` bigint(20) unsigned DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `due_at` datetime DEFAULT NULL,
  `first_response_at` datetime DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  `resolution` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `desk_tickets_workspace_id_number_unique` (`workspace_id`,`number`),
  KEY `desk_tickets_assignee_member_id_foreign` (`assignee_member_id`),
  KEY `desk_tickets_created_by_foreign` (`created_by`),
  KEY `desk_tickets_workspace_id_status_index` (`workspace_id`,`status`),
  KEY `desk_tickets_workspace_id_priority_index` (`workspace_id`,`priority`),
  KEY `desk_tickets_workspace_id_due_at_index` (`workspace_id`,`due_at`),
  KEY `desk_tickets_workspace_id_assignee_member_id_index` (`workspace_id`,`assignee_member_id`),
  KEY `desk_tickets_party_id_index` (`party_id`),
  CONSTRAINT `desk_tickets_assignee_member_id_foreign` FOREIGN KEY (`assignee_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `desk_tickets_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `desk_tickets_party_id_foreign` FOREIGN KEY (`party_id`) REFERENCES `accounting_parties` (`id`),
  CONSTRAINT `desk_tickets_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `device_events`
--

DROP TABLE IF EXISTS `device_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `device_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `device_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `name` varchar(80) NOT NULL,
  `properties` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`properties`)),
  `ip_address` varchar(45) DEFAULT NULL,
  `occurred_at` timestamp NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `device_events_device_id_occurred_at_index` (`device_id`,`occurred_at`),
  KEY `device_events_user_id_occurred_at_index` (`user_id`,`occurred_at`),
  KEY `device_events_name_occurred_at_index` (`name`,`occurred_at`),
  CONSTRAINT `device_events_device_id_foreign` FOREIGN KEY (`device_id`) REFERENCES `devices` (`id`) ON DELETE CASCADE,
  CONSTRAINT `device_events_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `device_locations`
--

DROP TABLE IF EXISTS `device_locations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `device_locations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `device_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `screen` varchar(80) DEFAULT NULL,
  `latitude` decimal(10,7) NOT NULL,
  `longitude` decimal(10,7) NOT NULL,
  `accuracy` decimal(8,2) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `captured_at` timestamp NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `device_locations_user_id_captured_at_index` (`user_id`,`captured_at`),
  KEY `device_locations_device_id_captured_at_index` (`device_id`,`captured_at`),
  KEY `device_locations_screen_captured_at_index` (`screen`,`captured_at`),
  CONSTRAINT `device_locations_device_id_foreign` FOREIGN KEY (`device_id`) REFERENCES `devices` (`id`) ON DELETE CASCADE,
  CONSTRAINT `device_locations_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `device_tokens`
--

DROP TABLE IF EXISTS `device_tokens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `device_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `token` varchar(512) NOT NULL,
  `platform` varchar(16) NOT NULL DEFAULT 'android',
  `device_name` varchar(120) DEFAULT NULL,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `last_sent_at` timestamp NULL DEFAULT NULL,
  `last_error_at` timestamp NULL DEFAULT NULL,
  `last_error` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `device_tokens_token_unique` (`token`),
  KEY `device_tokens_user_id_platform_index` (`user_id`,`platform`),
  CONSTRAINT `device_tokens_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `devices`
--

DROP TABLE IF EXISTS `devices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `devices` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `install_id` varchar(64) NOT NULL,
  `platform` varchar(16) NOT NULL DEFAULT 'android',
  `device_name` varchar(120) DEFAULT NULL,
  `device_model` varchar(120) DEFAULT NULL,
  `manufacturer` varchar(120) DEFAULT NULL,
  `os_version` varchar(60) DEFAULT NULL,
  `app_version` varchar(40) DEFAULT NULL,
  `app_build` varchar(40) DEFAULT NULL,
  `locale` varchar(20) DEFAULT NULL,
  `timezone` varchar(64) DEFAULT NULL,
  `is_tablet` tinyint(1) NOT NULL DEFAULT 0,
  `push_token` varchar(512) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` varchar(500) DEFAULT NULL,
  `uninstall_secret` varchar(64) NOT NULL,
  `first_seen_at` timestamp NULL DEFAULT NULL,
  `last_seen_at` timestamp NULL DEFAULT NULL,
  `last_login_at` timestamp NULL DEFAULT NULL,
  `uninstalled_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `devices_install_id_unique` (`install_id`),
  KEY `devices_user_id_last_seen_at_index` (`user_id`,`last_seen_at`),
  KEY `devices_last_seen_at_index` (`last_seen_at`),
  KEY `devices_platform_index` (`platform`),
  CONSTRAINT `devices_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dictionary_entries`
--

DROP TABLE IF EXISTS `dictionary_entries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `dictionary_entries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `word` varchar(120) NOT NULL,
  `myanmar` varchar(255) NOT NULL,
  `myanmar_search` longtext DEFAULT NULL,
  `pronunciation` varchar(160) DEFAULT NULL,
  `part_of_speech` varchar(40) DEFAULT NULL,
  `definition` text NOT NULL,
  `definition_html` longtext DEFAULT NULL,
  `example` text DEFAULT NULL,
  `example_myanmar` text DEFAULT NULL,
  `category` varchar(40) NOT NULL DEFAULT 'everyday',
  `source` varchar(24) NOT NULL DEFAULT 'atutu',
  `source_ref` varchar(64) DEFAULT NULL,
  `image_path` varchar(255) DEFAULT NULL,
  `image_mime` varchar(32) DEFAULT NULL,
  `synonyms` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`synonyms`)),
  `keywords` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`keywords`)),
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `frequency` int(10) unsigned NOT NULL DEFAULT 0,
  `is_curated` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `dictionary_entries_source_source_ref_unique` (`source`,`source_ref`),
  KEY `dictionary_entries_word_index` (`word`),
  KEY `dictionary_entries_category_index` (`category`),
  KEY `dictionary_entries_source_index` (`source`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dictionary_favorites`
--

DROP TABLE IF EXISTS `dictionary_favorites`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `dictionary_favorites` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `dictionary_entry_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `dictionary_favorites_user_id_dictionary_entry_id_unique` (`user_id`,`dictionary_entry_id`),
  KEY `dictionary_favorites_dictionary_entry_id_foreign` (`dictionary_entry_id`),
  CONSTRAINT `dictionary_favorites_dictionary_entry_id_foreign` FOREIGN KEY (`dictionary_entry_id`) REFERENCES `dictionary_entries` (`id`) ON DELETE CASCADE,
  CONSTRAINT `dictionary_favorites_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dictionary_quiz_results`
--

DROP TABLE IF EXISTS `dictionary_quiz_results`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `dictionary_quiz_results` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `score` smallint(5) unsigned NOT NULL,
  `total` smallint(5) unsigned NOT NULL,
  `category` varchar(40) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `dictionary_quiz_results_user_id_created_at_index` (`user_id`,`created_at`),
  CONSTRAINT `dictionary_quiz_results_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dining_reservations`
--

DROP TABLE IF EXISTS `dining_reservations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `dining_reservations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `reference` varchar(40) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `dining_venue_id` bigint(20) unsigned NOT NULL,
  `dining_table_id` bigint(20) unsigned DEFAULT NULL,
  `provider_user_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'confirmed',
  `payment_status` varchar(20) NOT NULL DEFAULT 'paid',
  `reservation_date` date NOT NULL,
  `reservation_time` varchar(5) NOT NULL,
  `party_size` smallint(5) unsigned NOT NULL,
  `guest_name` varchar(120) NOT NULL,
  `guest_phone` varchar(30) DEFAULT NULL,
  `guest_email` varchar(190) DEFAULT NULL,
  `special_requests` text DEFAULT NULL,
  `deposit_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `total` bigint(20) unsigned NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL,
  `refund_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `cancelled_by` bigint(20) unsigned DEFAULT NULL,
  `cancel_reason` varchar(300) DEFAULT NULL,
  `seated_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `settled_at` timestamp NULL DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `dining_reservations_reference_unique` (`reference`),
  KEY `dining_reservations_cancelled_by_foreign` (`cancelled_by`),
  KEY `dining_reservations_user_id_status_index` (`user_id`,`status`),
  KEY `dining_reservations_dining_venue_id_reservation_date_index` (`dining_venue_id`,`reservation_date`),
  KEY `dining_reservations_provider_user_id_status_index` (`provider_user_id`,`status`),
  KEY `dining_table_slot_index` (`dining_table_id`,`reservation_date`,`reservation_time`),
  CONSTRAINT `dining_reservations_cancelled_by_foreign` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `dining_reservations_dining_table_id_foreign` FOREIGN KEY (`dining_table_id`) REFERENCES `dining_tables` (`id`) ON DELETE SET NULL,
  CONSTRAINT `dining_reservations_dining_venue_id_foreign` FOREIGN KEY (`dining_venue_id`) REFERENCES `dining_venues` (`id`) ON DELETE CASCADE,
  CONSTRAINT `dining_reservations_provider_user_id_foreign` FOREIGN KEY (`provider_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `dining_reservations_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dining_tables`
--

DROP TABLE IF EXISTS `dining_tables`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `dining_tables` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `dining_venue_id` bigint(20) unsigned NOT NULL,
  `name` varchar(80) NOT NULL,
  `capacity` smallint(5) unsigned NOT NULL DEFAULT 2,
  `area` varchar(80) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `position` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `dining_tables_dining_venue_id_is_active_index` (`dining_venue_id`,`is_active`),
  CONSTRAINT `dining_tables_dining_venue_id_foreign` FOREIGN KEY (`dining_venue_id`) REFERENCES `dining_venues` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `dining_venues`
--

DROP TABLE IF EXISTS `dining_venues`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `dining_venues` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(140) NOT NULL,
  `name` varchar(160) NOT NULL,
  `cuisine` varchar(80) NOT NULL,
  `description` text DEFAULT NULL,
  `address` varchar(255) NOT NULL,
  `city` varchar(120) NOT NULL,
  `area` varchar(120) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `price_level` tinyint(3) unsigned NOT NULL DEFAULT 2,
  `opening_hours` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`opening_hours`)),
  `amenities` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`amenities`)),
  `images` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`images`)),
  `cover_image_url` varchar(500) DEFAULT NULL,
  `rating_avg` decimal(3,2) NOT NULL DEFAULT 0.00,
  `reviews_count` int(10) unsigned NOT NULL DEFAULT 0,
  `deposit_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `provider_user_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `published_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `dining_venues_slug_unique` (`slug`),
  KEY `dining_venues_city_status_index` (`city`,`status`),
  KEY `dining_venues_status_is_featured_index` (`status`,`is_featured`),
  KEY `dining_venues_provider_user_id_status_index` (`provider_user_id`,`status`),
  CONSTRAINT `dining_venues_provider_user_id_foreign` FOREIGN KEY (`provider_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `discounts`
--

DROP TABLE IF EXISTS `discounts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `discounts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `type` varchar(20) NOT NULL DEFAULT 'percent',
  `value` bigint(20) NOT NULL,
  `min_subtotal` bigint(20) NOT NULL DEFAULT 0,
  `max_discount` bigint(20) DEFAULT NULL,
  `applies_to` varchar(20) NOT NULL DEFAULT 'all',
  `shop_category_id` bigint(20) unsigned DEFAULT NULL,
  `product_id` bigint(20) unsigned DEFAULT NULL,
  `vendor_id` bigint(20) unsigned DEFAULT NULL,
  `priority` int(11) NOT NULL DEFAULT 0,
  `starts_at` timestamp NULL DEFAULT NULL,
  `ends_at` timestamp NULL DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `discounts_shop_category_id_foreign` (`shop_category_id`),
  KEY `discounts_product_id_foreign` (`product_id`),
  KEY `discounts_vendor_id_foreign` (`vendor_id`),
  KEY `discounts_is_active_starts_at_ends_at_index` (`is_active`,`starts_at`,`ends_at`),
  CONSTRAINT `discounts_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE SET NULL,
  CONSTRAINT `discounts_shop_category_id_foreign` FOREIGN KEY (`shop_category_id`) REFERENCES `shop_categories` (`id`) ON DELETE SET NULL,
  CONSTRAINT `discounts_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `donation_campaign_updates`
--

DROP TABLE IF EXISTS `donation_campaign_updates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `donation_campaign_updates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `donation_campaign_id` bigint(20) unsigned NOT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `title` varchar(160) NOT NULL,
  `body` text DEFAULT NULL,
  `image_url` varchar(500) DEFAULT NULL,
  `published_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `donation_campaign_updates_created_by_foreign` (`created_by`),
  KEY `donation_campaign_updates_campaign_published_index` (`donation_campaign_id`,`published_at`),
  CONSTRAINT `donation_campaign_updates_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `donation_campaign_updates_donation_campaign_id_foreign` FOREIGN KEY (`donation_campaign_id`) REFERENCES `donation_campaigns` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `donation_campaigns`
--

DROP TABLE IF EXISTS `donation_campaigns`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `donation_campaigns` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(160) NOT NULL,
  `slug` varchar(180) NOT NULL,
  `organization` varchar(160) NOT NULL,
  `category` varchar(40) NOT NULL DEFAULT 'community',
  `description` text DEFAULT NULL,
  `image_url` varchar(500) DEFAULT NULL,
  `goal_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `ends_at` timestamp NULL DEFAULT NULL,
  `paused_at` timestamp NULL DEFAULT NULL,
  `closed_at` timestamp NULL DEFAULT NULL,
  `halfway_notified_at` timestamp NULL DEFAULT NULL,
  `goal_reached_at` timestamp NULL DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `position` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `donation_campaigns_slug_unique` (`slug`),
  KEY `donation_campaigns_is_active_position_index` (`is_active`,`position`),
  KEY `donation_campaigns_is_active_is_featured_index` (`is_active`,`is_featured`),
  KEY `donation_campaigns_is_active_category_index` (`is_active`,`category`),
  KEY `donation_campaigns_created_by_foreign` (`created_by`),
  KEY `donation_campaigns_is_active_paused_at_index` (`is_active`,`paused_at`),
  CONSTRAINT `donation_campaigns_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `donation_recurring_plans`
--

DROP TABLE IF EXISTS `donation_recurring_plans`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `donation_recurring_plans` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `donation_campaign_id` bigint(20) unsigned NOT NULL,
  `amount` bigint(20) unsigned NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `frequency` varchar(20) NOT NULL DEFAULT 'monthly',
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `anonymous` tinyint(1) NOT NULL DEFAULT 0,
  `message` varchar(300) DEFAULT NULL,
  `next_run_at` timestamp NOT NULL,
  `last_run_at` timestamp NULL DEFAULT NULL,
  `last_donation_id` bigint(20) unsigned DEFAULT NULL,
  `failures` smallint(5) unsigned NOT NULL DEFAULT 0,
  `paused_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `donation_recurring_plans_last_donation_id_foreign` (`last_donation_id`),
  KEY `donation_recurring_plans_status_next_run_at_index` (`status`,`next_run_at`),
  KEY `donation_recurring_plans_user_id_status_index` (`user_id`,`status`),
  KEY `donation_recurring_plans_donation_campaign_id_status_index` (`donation_campaign_id`,`status`),
  CONSTRAINT `donation_recurring_plans_donation_campaign_id_foreign` FOREIGN KEY (`donation_campaign_id`) REFERENCES `donation_campaigns` (`id`) ON DELETE CASCADE,
  CONSTRAINT `donation_recurring_plans_last_donation_id_foreign` FOREIGN KEY (`last_donation_id`) REFERENCES `donations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `donation_recurring_plans_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `donations`
--

DROP TABLE IF EXISTS `donations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `donations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `reference` varchar(40) DEFAULT NULL,
  `donation_campaign_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `recurring_plan_id` bigint(20) unsigned DEFAULT NULL,
  `amount` bigint(20) unsigned NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `message` varchar(300) DEFAULT NULL,
  `anonymous` tinyint(1) NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'completed',
  `refunded_at` timestamp NULL DEFAULT NULL,
  `refunded_by` bigint(20) unsigned DEFAULT NULL,
  `refund_reason` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `donations_reference_unique` (`reference`),
  KEY `donations_donation_campaign_id_created_at_index` (`donation_campaign_id`,`created_at`),
  KEY `donations_user_id_created_at_index` (`user_id`,`created_at`),
  KEY `donations_refunded_by_foreign` (`refunded_by`),
  KEY `donations_status_created_at_index` (`status`,`created_at`),
  KEY `donations_donation_campaign_id_status_index` (`donation_campaign_id`,`status`),
  KEY `donations_recurring_plan_id_foreign` (`recurring_plan_id`),
  CONSTRAINT `donations_donation_campaign_id_foreign` FOREIGN KEY (`donation_campaign_id`) REFERENCES `donation_campaigns` (`id`) ON DELETE CASCADE,
  CONSTRAINT `donations_recurring_plan_id_foreign` FOREIGN KEY (`recurring_plan_id`) REFERENCES `donation_recurring_plans` (`id`) ON DELETE SET NULL,
  CONSTRAINT `donations_refunded_by_foreign` FOREIGN KEY (`refunded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `donations_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `employee_profiles`
--

DROP TABLE IF EXISTS `employee_profiles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `employee_profiles` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `employee_code` varchar(40) DEFAULT NULL,
  `job_title` varchar(120) DEFAULT NULL,
  `department_id` bigint(20) unsigned DEFAULT NULL,
  `branch_id` bigint(20) unsigned DEFAULT NULL,
  `reports_to_member_id` bigint(20) unsigned DEFAULT NULL,
  `employment_type` varchar(20) NOT NULL DEFAULT 'full_time',
  `hired_at` date DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `employee_profiles_pair_unique` (`workspace_id`,`user_id`),
  UNIQUE KEY `employee_profiles_code_unique` (`workspace_id`,`employee_code`),
  KEY `employee_profiles_user_id_foreign` (`user_id`),
  KEY `employee_profiles_department_id_foreign` (`department_id`),
  KEY `employee_profiles_branch_id_foreign` (`branch_id`),
  KEY `employee_profiles_reports_to_member_id_foreign` (`reports_to_member_id`),
  KEY `employee_profiles_status_index` (`workspace_id`,`status`),
  CONSTRAINT `employee_profiles_branch_id_foreign` FOREIGN KEY (`branch_id`) REFERENCES `organization_branches` (`id`) ON DELETE SET NULL,
  CONSTRAINT `employee_profiles_department_id_foreign` FOREIGN KEY (`department_id`) REFERENCES `organization_departments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `employee_profiles_reports_to_member_id_foreign` FOREIGN KEY (`reports_to_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `employee_profiles_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `employee_profiles_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `exchange_rates`
--

DROP TABLE IF EXISTS `exchange_rates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `exchange_rates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `base_currency` char(3) NOT NULL,
  `quote_currency` char(3) NOT NULL,
  `rate` decimal(20,10) NOT NULL,
  `effective_at` timestamp NULL DEFAULT NULL,
  `source` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `exchange_rates_base_quote_effective_unique` (`base_currency`,`quote_currency`,`effective_at`),
  KEY `exchange_rates_base_quote_effective_index` (`base_currency`,`quote_currency`,`effective_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `export_jobs`
--

DROP TABLE IF EXISTS `export_jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `export_jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `app` varchar(40) DEFAULT NULL,
  `subject_type` varchar(40) NOT NULL,
  `format` varchar(10) NOT NULL DEFAULT 'csv',
  `filters` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`filters`)),
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `row_count` int(10) unsigned NOT NULL DEFAULT 0,
  `file_disk` varchar(40) NOT NULL DEFAULT 'local',
  `file_path` varchar(500) DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `requested_by_member_id` bigint(20) unsigned DEFAULT NULL,
  `started_at` timestamp NULL DEFAULT NULL,
  `finished_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `export_jobs_requested_by_member_id_foreign` (`requested_by_member_id`),
  KEY `export_jobs_lookup_index` (`workspace_id`,`subject_type`,`status`),
  CONSTRAINT `export_jobs_requested_by_member_id_foreign` FOREIGN KEY (`requested_by_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `export_jobs_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `failed_jobs`
--

DROP TABLE IF EXISTS `failed_jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `failed_jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `uuid` varchar(255) NOT NULL,
  `connection` text NOT NULL,
  `queue` text NOT NULL,
  `payload` longtext NOT NULL,
  `exception` longtext NOT NULL,
  `failed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `failed_jobs_uuid_unique` (`uuid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `gold_pos_branches`
--

DROP TABLE IF EXISTS `gold_pos_branches`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `gold_pos_branches` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `name` varchar(120) NOT NULL,
  `code` varchar(20) NOT NULL,
  `is_head_office` tinyint(1) NOT NULL DEFAULT 0,
  `address` varchar(200) DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `gold_pos_branches_workspace_id_code_unique` (`workspace_id`,`code`),
  KEY `gold_pos_branches_workspace_id_is_active_index` (`workspace_id`,`is_active`),
  CONSTRAINT `gold_pos_branches_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `gold_pos_lots`
--

DROP TABLE IF EXISTS `gold_pos_lots`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `gold_pos_lots` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `branch_id` bigint(20) unsigned NOT NULL,
  `number` varchar(20) NOT NULL,
  `label` varchar(160) NOT NULL,
  `kind` varchar(20) NOT NULL DEFAULT 'ornament',
  `item_id` bigint(20) unsigned DEFAULT NULL,
  `fineness` int(10) unsigned NOT NULL,
  `weight_ug` bigint(20) NOT NULL DEFAULT 0,
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `cost` bigint(20) NOT NULL DEFAULT 0,
  `making_charge` bigint(20) NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'in_stock',
  `source` varchar(20) NOT NULL DEFAULT 'buy',
  `party_id` bigint(20) unsigned DEFAULT NULL,
  `melted_from_lot_id` bigint(20) unsigned DEFAULT NULL,
  `note` varchar(300) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `gold_pos_lots_workspace_id_number_unique` (`workspace_id`,`number`),
  KEY `gold_pos_lots_item_id_foreign` (`item_id`),
  KEY `gold_pos_lots_party_id_foreign` (`party_id`),
  KEY `gold_pos_lots_melted_from_lot_id_foreign` (`melted_from_lot_id`),
  KEY `gold_pos_lots_status_index` (`workspace_id`,`status`),
  KEY `gold_pos_lots_branch_kind_index` (`branch_id`,`kind`),
  KEY `gold_pos_lots_fineness_index` (`workspace_id`,`fineness`),
  CONSTRAINT `gold_pos_lots_branch_id_foreign` FOREIGN KEY (`branch_id`) REFERENCES `gold_pos_branches` (`id`),
  CONSTRAINT `gold_pos_lots_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `market_price_items` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_lots_melted_from_lot_id_foreign` FOREIGN KEY (`melted_from_lot_id`) REFERENCES `gold_pos_lots` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_lots_party_id_foreign` FOREIGN KEY (`party_id`) REFERENCES `accounting_parties` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_lots_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `gold_pos_movements`
--

DROP TABLE IF EXISTS `gold_pos_movements`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `gold_pos_movements` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `branch_id` bigint(20) unsigned NOT NULL,
  `lot_id` bigint(20) unsigned DEFAULT NULL,
  `ticket_id` bigint(20) unsigned DEFAULT NULL,
  `pawn_id` bigint(20) unsigned DEFAULT NULL,
  `kind` varchar(20) NOT NULL,
  `weight_ug` bigint(20) NOT NULL DEFAULT 0,
  `fineness` int(10) unsigned DEFAULT NULL,
  `fine_weight_ug` bigint(20) NOT NULL DEFAULT 0,
  `value` bigint(20) NOT NULL DEFAULT 0,
  `occurred_on` date NOT NULL,
  `reason` varchar(200) DEFAULT NULL,
  `actor_member_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `gold_pos_movements_ticket_id_foreign` (`ticket_id`),
  KEY `gold_pos_movements_pawn_id_foreign` (`pawn_id`),
  KEY `gold_pos_movements_actor_member_id_foreign` (`actor_member_id`),
  KEY `gold_pos_movements_when_index` (`workspace_id`,`occurred_on`),
  KEY `gold_pos_movements_branch_index` (`branch_id`,`kind`),
  KEY `gold_pos_movements_lot_index` (`lot_id`,`kind`),
  CONSTRAINT `gold_pos_movements_actor_member_id_foreign` FOREIGN KEY (`actor_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_movements_branch_id_foreign` FOREIGN KEY (`branch_id`) REFERENCES `gold_pos_branches` (`id`) ON DELETE CASCADE,
  CONSTRAINT `gold_pos_movements_lot_id_foreign` FOREIGN KEY (`lot_id`) REFERENCES `gold_pos_lots` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_movements_pawn_id_foreign` FOREIGN KEY (`pawn_id`) REFERENCES `gold_pos_pawns` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_movements_ticket_id_foreign` FOREIGN KEY (`ticket_id`) REFERENCES `gold_pos_tickets` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_movements_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `gold_pos_pawn_payments`
--

DROP TABLE IF EXISTS `gold_pos_pawn_payments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `gold_pos_pawn_payments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `pawn_id` bigint(20) unsigned NOT NULL,
  `kind` varchar(20) NOT NULL,
  `amount` bigint(20) NOT NULL DEFAULT 0,
  `interest_outstanding` bigint(20) NOT NULL DEFAULT 0,
  `occurred_on` date NOT NULL,
  `payment_method` varchar(20) NOT NULL DEFAULT 'cash',
  `note` varchar(300) DEFAULT NULL,
  `journal_id` bigint(20) unsigned DEFAULT NULL,
  `actor_member_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `gold_pos_pawn_payments_journal_id_foreign` (`journal_id`),
  KEY `gold_pos_pawn_payments_actor_member_id_foreign` (`actor_member_id`),
  KEY `gold_pos_pawn_payments_pawn_index` (`pawn_id`,`kind`),
  KEY `gold_pos_pawn_payments_when_index` (`workspace_id`,`occurred_on`),
  CONSTRAINT `gold_pos_pawn_payments_actor_member_id_foreign` FOREIGN KEY (`actor_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_pawn_payments_journal_id_foreign` FOREIGN KEY (`journal_id`) REFERENCES `accounting_journals` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_pawn_payments_pawn_id_foreign` FOREIGN KEY (`pawn_id`) REFERENCES `gold_pos_pawns` (`id`) ON DELETE CASCADE,
  CONSTRAINT `gold_pos_pawn_payments_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `gold_pos_pawns`
--

DROP TABLE IF EXISTS `gold_pos_pawns`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `gold_pos_pawns` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `branch_id` bigint(20) unsigned NOT NULL,
  `lot_id` bigint(20) unsigned DEFAULT NULL,
  `number` varchar(20) NOT NULL,
  `party_id` bigint(20) unsigned NOT NULL,
  `description` varchar(200) NOT NULL,
  `fineness` int(10) unsigned NOT NULL,
  `weight_ug` bigint(20) NOT NULL DEFAULT 0,
  `fine_weight_ug` bigint(20) NOT NULL DEFAULT 0,
  `valuation` bigint(20) NOT NULL DEFAULT 0,
  `principal` bigint(20) NOT NULL DEFAULT 0,
  `interest_bps` int(10) unsigned NOT NULL DEFAULT 0,
  `start_on` date NOT NULL,
  `due_on` date NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `principal_repaid` bigint(20) NOT NULL DEFAULT 0,
  `interest_repaid` bigint(20) NOT NULL DEFAULT 0,
  `extensions` smallint(5) unsigned NOT NULL DEFAULT 0,
  `last_interest_on` date DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  `journal_id` bigint(20) unsigned DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `payment_method` varchar(20) NOT NULL DEFAULT 'cash',
  `payment_reference` varchar(60) DEFAULT NULL,
  `note` varchar(300) DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `gold_pos_pawns_workspace_id_number_unique` (`workspace_id`,`number`),
  KEY `gold_pos_pawns_lot_id_foreign` (`lot_id`),
  KEY `gold_pos_pawns_journal_id_foreign` (`journal_id`),
  KEY `gold_pos_pawns_created_by_foreign` (`created_by`),
  KEY `gold_pos_pawns_status_index` (`workspace_id`,`status`),
  KEY `gold_pos_pawns_due_index` (`branch_id`,`due_on`),
  KEY `gold_pos_pawns_party_id_index` (`party_id`),
  CONSTRAINT `gold_pos_pawns_branch_id_foreign` FOREIGN KEY (`branch_id`) REFERENCES `gold_pos_branches` (`id`),
  CONSTRAINT `gold_pos_pawns_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_pawns_journal_id_foreign` FOREIGN KEY (`journal_id`) REFERENCES `accounting_journals` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_pawns_lot_id_foreign` FOREIGN KEY (`lot_id`) REFERENCES `gold_pos_lots` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_pawns_party_id_foreign` FOREIGN KEY (`party_id`) REFERENCES `accounting_parties` (`id`),
  CONSTRAINT `gold_pos_pawns_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `gold_pos_rates`
--

DROP TABLE IF EXISTS `gold_pos_rates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `gold_pos_rates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `branch_id` bigint(20) unsigned DEFAULT NULL,
  `kind` varchar(10) NOT NULL,
  `fineness` int(10) unsigned NOT NULL,
  `price_per_kyattha` bigint(20) NOT NULL DEFAULT 0,
  `making_charge_per_kyattha` bigint(20) NOT NULL DEFAULT 0,
  `wastage_bps` smallint(5) unsigned NOT NULL DEFAULT 0,
  `effective_on` date NOT NULL,
  `note` varchar(200) DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `gold_pos_rates_branch_id_foreign` (`branch_id`),
  KEY `gold_pos_rates_created_by_foreign` (`created_by`),
  KEY `gold_pos_rates_card_index` (`workspace_id`,`kind`,`effective_on`),
  KEY `gold_pos_rates_branch_index` (`workspace_id`,`branch_id`),
  CONSTRAINT `gold_pos_rates_branch_id_foreign` FOREIGN KEY (`branch_id`) REFERENCES `gold_pos_branches` (`id`) ON DELETE CASCADE,
  CONSTRAINT `gold_pos_rates_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_rates_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `gold_pos_ticket_lines`
--

DROP TABLE IF EXISTS `gold_pos_ticket_lines`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `gold_pos_ticket_lines` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `ticket_id` bigint(20) unsigned NOT NULL,
  `lot_id` bigint(20) unsigned DEFAULT NULL,
  `direction` varchar(10) NOT NULL,
  `label` varchar(160) NOT NULL,
  `kind` varchar(20) NOT NULL DEFAULT 'ornament',
  `fineness` int(10) unsigned NOT NULL,
  `weight_ug` bigint(20) NOT NULL DEFAULT 0,
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `rate_per_kyattha` bigint(20) NOT NULL DEFAULT 0,
  `making_charge` bigint(20) NOT NULL DEFAULT 0,
  `amount` bigint(20) NOT NULL DEFAULT 0,
  `cost` bigint(20) NOT NULL DEFAULT 0,
  `position` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `gold_pos_ticket_lines_lot_id_foreign` (`lot_id`),
  KEY `gold_pos_lines_ticket_index` (`ticket_id`,`direction`),
  KEY `gold_pos_lines_lot_index` (`workspace_id`,`lot_id`),
  CONSTRAINT `gold_pos_ticket_lines_lot_id_foreign` FOREIGN KEY (`lot_id`) REFERENCES `gold_pos_lots` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_ticket_lines_ticket_id_foreign` FOREIGN KEY (`ticket_id`) REFERENCES `gold_pos_tickets` (`id`) ON DELETE CASCADE,
  CONSTRAINT `gold_pos_ticket_lines_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `gold_pos_tickets`
--

DROP TABLE IF EXISTS `gold_pos_tickets`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `gold_pos_tickets` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `branch_id` bigint(20) unsigned NOT NULL,
  `target_branch_id` bigint(20) unsigned DEFAULT NULL,
  `number` varchar(20) NOT NULL,
  `kind` varchar(20) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'posted',
  `party_id` bigint(20) unsigned DEFAULT NULL,
  `occurred_on` date NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `gross_weight_ug` bigint(20) NOT NULL DEFAULT 0,
  `fine_weight_ug` bigint(20) NOT NULL DEFAULT 0,
  `wastage_ug` bigint(20) NOT NULL DEFAULT 0,
  `stock_in_value` bigint(20) NOT NULL DEFAULT 0,
  `stock_out_cost` bigint(20) NOT NULL DEFAULT 0,
  `sell_value` bigint(20) NOT NULL DEFAULT 0,
  `making_charge` bigint(20) NOT NULL DEFAULT 0,
  `discount` bigint(20) NOT NULL DEFAULT 0,
  `money_in` bigint(20) NOT NULL DEFAULT 0,
  `money_out` bigint(20) NOT NULL DEFAULT 0,
  `payment_method` varchar(20) NOT NULL DEFAULT 'cash',
  `payment_reference` varchar(60) DEFAULT NULL,
  `jeweler` varchar(120) DEFAULT NULL,
  `journal_id` bigint(20) unsigned DEFAULT NULL,
  `note` varchar(300) DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `voided_at` datetime DEFAULT NULL,
  `void_reason` varchar(300) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `gold_pos_tickets_workspace_id_number_unique` (`workspace_id`,`number`),
  KEY `gold_pos_tickets_target_branch_id_foreign` (`target_branch_id`),
  KEY `gold_pos_tickets_journal_id_foreign` (`journal_id`),
  KEY `gold_pos_tickets_created_by_foreign` (`created_by`),
  KEY `gold_pos_tickets_kind_index` (`workspace_id`,`kind`,`occurred_on`),
  KEY `gold_pos_tickets_branch_index` (`branch_id`,`status`),
  KEY `gold_pos_tickets_party_id_index` (`party_id`),
  CONSTRAINT `gold_pos_tickets_branch_id_foreign` FOREIGN KEY (`branch_id`) REFERENCES `gold_pos_branches` (`id`),
  CONSTRAINT `gold_pos_tickets_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_tickets_journal_id_foreign` FOREIGN KEY (`journal_id`) REFERENCES `accounting_journals` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_tickets_party_id_foreign` FOREIGN KEY (`party_id`) REFERENCES `accounting_parties` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_tickets_target_branch_id_foreign` FOREIGN KEY (`target_branch_id`) REFERENCES `gold_pos_branches` (`id`) ON DELETE SET NULL,
  CONSTRAINT `gold_pos_tickets_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `hazard_bulletins`
--

DROP TABLE IF EXISTS `hazard_bulletins`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `hazard_bulletins` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `hazard` varchar(32) NOT NULL,
  `severity` varchar(12) NOT NULL DEFAULT 'warning',
  `title` varchar(180) NOT NULL,
  `title_myanmar` varchar(180) DEFAULT NULL,
  `body` text NOT NULL,
  `body_myanmar` text DEFAULT NULL,
  `advice` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`advice`)),
  `place` varchar(160) DEFAULT NULL,
  `lat` decimal(9,6) DEFAULT NULL,
  `lng` decimal(9,6) DEFAULT NULL,
  `radius_km` int(10) unsigned NOT NULL DEFAULT 0,
  `source_name` varchar(140) NOT NULL,
  `source_url` varchar(400) DEFAULT NULL,
  `published_at` timestamp NOT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `hazard_bulletins_created_by_foreign` (`created_by`),
  KEY `hazard_bulletins_is_active_published_at_index` (`is_active`,`published_at`),
  KEY `hazard_bulletins_hazard_is_active_index` (`hazard`,`is_active`),
  KEY `hazard_bulletins_lat_lng_index` (`lat`,`lng`),
  CONSTRAINT `hazard_bulletins_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `help_articles`
--

DROP TABLE IF EXISTS `help_articles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `help_articles` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `category_id` bigint(20) unsigned NOT NULL,
  `title` varchar(200) NOT NULL,
  `slug` varchar(240) NOT NULL,
  `summary` varchar(300) DEFAULT NULL,
  `body` text DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `author_member_id` bigint(20) unsigned DEFAULT NULL,
  `published_at` datetime DEFAULT NULL,
  `views` bigint(20) unsigned NOT NULL DEFAULT 0,
  `helpful_count` bigint(20) unsigned NOT NULL DEFAULT 0,
  `not_helpful_count` bigint(20) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `help_articles_workspace_id_slug_unique` (`workspace_id`,`slug`),
  KEY `help_articles_category_id_foreign` (`category_id`),
  KEY `help_articles_author_member_id_foreign` (`author_member_id`),
  KEY `help_articles_workspace_id_status_index` (`workspace_id`,`status`),
  KEY `help_articles_workspace_id_category_id_status_index` (`workspace_id`,`category_id`,`status`),
  KEY `help_articles_workspace_id_views_index` (`workspace_id`,`views`),
  CONSTRAINT `help_articles_author_member_id_foreign` FOREIGN KEY (`author_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `help_articles_category_id_foreign` FOREIGN KEY (`category_id`) REFERENCES `help_categories` (`id`),
  CONSTRAINT `help_articles_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `help_categories`
--

DROP TABLE IF EXISTS `help_categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `help_categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `name` varchar(80) NOT NULL,
  `slug` varchar(100) NOT NULL,
  `description` varchar(300) DEFAULT NULL,
  `position` int(10) unsigned NOT NULL DEFAULT 1,
  `is_public` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `help_categories_workspace_id_slug_unique` (`workspace_id`,`slug`),
  KEY `help_categories_workspace_id_position_index` (`workspace_id`,`position`),
  CONSTRAINT `help_categories_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `hire_bids`
--

DROP TABLE IF EXISTS `hire_bids`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `hire_bids` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `service_request_id` bigint(20) unsigned NOT NULL,
  `hire_profile_id` bigint(20) unsigned NOT NULL,
  `professional_id` bigint(20) unsigned NOT NULL,
  `team_id` bigint(20) unsigned DEFAULT NULL,
  `amount` bigint(20) NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `eta_minutes` smallint(5) unsigned DEFAULT NULL,
  `message` text DEFAULT NULL,
  `status` varchar(12) NOT NULL DEFAULT 'pending',
  `expires_at` timestamp NULL DEFAULT NULL,
  `responded_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `conversation_id` bigint(20) unsigned DEFAULT NULL,
  `source` varchar(20) NOT NULL DEFAULT 'request_feed',
  `withdrawn_at` timestamp NULL DEFAULT NULL,
  `rejected_reason` varchar(191) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `hire_bids_service_request_id_hire_profile_id_unique` (`service_request_id`,`hire_profile_id`),
  KEY `hire_bids_professional_id_foreign` (`professional_id`),
  KEY `hire_bids_hire_profile_id_status_index` (`hire_profile_id`,`status`),
  KEY `hire_bids_conversation_id_index` (`conversation_id`),
  KEY `hire_bids_team_id_status_index` (`team_id`,`status`),
  CONSTRAINT `hire_bids_conversation_id_foreign` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hire_bids_hire_profile_id_foreign` FOREIGN KEY (`hire_profile_id`) REFERENCES `hire_profiles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hire_bids_professional_id_foreign` FOREIGN KEY (`professional_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hire_bids_service_request_id_foreign` FOREIGN KEY (`service_request_id`) REFERENCES `hire_service_requests` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hire_bids_team_id_foreign` FOREIGN KEY (`team_id`) REFERENCES `job_teams` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `hire_invoice_sessions`
--

DROP TABLE IF EXISTS `hire_invoice_sessions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `hire_invoice_sessions` (
  `invoice_id` bigint(20) unsigned NOT NULL,
  `session_id` bigint(20) unsigned NOT NULL,
  `amount` bigint(20) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`invoice_id`,`session_id`),
  UNIQUE KEY `hire_invoice_sessions_session_id_unique` (`session_id`),
  CONSTRAINT `hire_invoice_sessions_invoice_id_foreign` FOREIGN KEY (`invoice_id`) REFERENCES `hire_invoices` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hire_invoice_sessions_session_id_foreign` FOREIGN KEY (`session_id`) REFERENCES `hire_job_sessions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `hire_invoices`
--

DROP TABLE IF EXISTS `hire_invoices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `hire_invoices` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(30) NOT NULL,
  `service_request_id` bigint(20) unsigned NOT NULL,
  `customer_id` bigint(20) unsigned NOT NULL,
  `professional_id` bigint(20) unsigned NOT NULL,
  `team_id` bigint(20) unsigned DEFAULT NULL,
  `payment_id` bigint(20) unsigned DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `items` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`items`)),
  `subtotal` bigint(20) NOT NULL,
  `platform_fee` bigint(20) NOT NULL,
  `total` bigint(20) NOT NULL,
  `professional_payout` bigint(20) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'issued',
  `issued_at` timestamp NOT NULL,
  `paid_at` timestamp NULL DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `sequence` smallint(5) unsigned NOT NULL DEFAULT 1,
  `job_type` varchar(24) DEFAULT NULL,
  `settlement_plan` varchar(16) NOT NULL DEFAULT 'per_session',
  `period_start` timestamp NULL DEFAULT NULL,
  `period_end` timestamp NULL DEFAULT NULL,
  `commission_bps` smallint(5) unsigned NOT NULL DEFAULT 1000,
  `commission_status` varchar(16) NOT NULL DEFAULT 'pending',
  `commission_collected_at` timestamp NULL DEFAULT NULL,
  `payment_channel` varchar(16) DEFAULT NULL,
  `customer_sent_at` timestamp NULL DEFAULT NULL,
  `professional_received_at` timestamp NULL DEFAULT NULL,
  `due_at` timestamp NULL DEFAULT NULL,
  `disputed_at` timestamp NULL DEFAULT NULL,
  `voided_at` timestamp NULL DEFAULT NULL,
  `void_reason` varchar(191) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `hire_invoices_number_unique` (`number`),
  UNIQUE KEY `uq_hire_invoices_request_sequence` (`service_request_id`,`sequence`),
  KEY `hire_invoices_payment_id_foreign` (`payment_id`),
  KEY `hire_invoices_customer_id_created_at_index` (`customer_id`,`created_at`),
  KEY `hire_invoices_professional_id_created_at_index` (`professional_id`,`created_at`),
  KEY `idx_hire_invoices_status_due` (`status`,`due_at`),
  KEY `idx_hire_invoices_professional_status` (`professional_id`,`status`),
  KEY `hire_invoices_team_id_status_index` (`team_id`,`status`),
  CONSTRAINT `hire_invoices_customer_id_foreign` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hire_invoices_payment_id_foreign` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hire_invoices_professional_id_foreign` FOREIGN KEY (`professional_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hire_invoices_service_request_id_foreign` FOREIGN KEY (`service_request_id`) REFERENCES `hire_service_requests` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hire_invoices_team_id_foreign` FOREIGN KEY (`team_id`) REFERENCES `job_teams` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `hire_job_sessions`
--

DROP TABLE IF EXISTS `hire_job_sessions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `hire_job_sessions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `request_id` bigint(20) unsigned NOT NULL,
  `offer_id` bigint(20) unsigned NOT NULL,
  `professional_id` bigint(20) unsigned NOT NULL,
  `sequence` smallint(5) unsigned NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'scheduled',
  `scheduled_start_at` timestamp NOT NULL,
  `scheduled_end_at` timestamp NULL DEFAULT NULL,
  `duration_minutes` smallint(5) unsigned DEFAULT NULL,
  `started_at` timestamp NULL DEFAULT NULL,
  `work_completed_at` timestamp NULL DEFAULT NULL,
  `approved_at` timestamp NULL DEFAULT NULL,
  `settled_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `cancelled_by` bigint(20) unsigned DEFAULT NULL,
  `cancellation_reason` varchar(191) DEFAULT NULL,
  `hours_worked` decimal(5,2) DEFAULT NULL,
  `amount` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `professional_notes` text DEFAULT NULL,
  `evidence` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`evidence`)),
  `rework_count` smallint(5) unsigned NOT NULL DEFAULT 0,
  `rework_reason` varchar(500) DEFAULT NULL,
  `last_rework_at` timestamp NULL DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_hire_sessions_request_sequence` (`request_id`,`sequence`),
  KEY `idx_hire_sessions_status_start` (`status`,`scheduled_start_at`),
  KEY `idx_hire_sessions_professional` (`professional_id`,`status`),
  KEY `idx_hire_sessions_request_status` (`request_id`,`status`,`sequence`),
  KEY `hire_job_sessions_offer_id_index` (`offer_id`),
  KEY `hire_job_sessions_cancelled_by_foreign` (`cancelled_by`),
  CONSTRAINT `hire_job_sessions_cancelled_by_foreign` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hire_job_sessions_offer_id_foreign` FOREIGN KEY (`offer_id`) REFERENCES `hire_offers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hire_job_sessions_professional_id_foreign` FOREIGN KEY (`professional_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hire_job_sessions_request_id_foreign` FOREIGN KEY (`request_id`) REFERENCES `hire_service_requests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `hire_offers`
--

DROP TABLE IF EXISTS `hire_offers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `hire_offers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `request_id` bigint(20) unsigned NOT NULL,
  `conversation_id` bigint(20) unsigned NOT NULL,
  `message_id` bigint(20) unsigned DEFAULT NULL,
  `created_by` bigint(20) unsigned NOT NULL,
  `offered_by` varchar(16) NOT NULL,
  `professional_id` bigint(20) unsigned DEFAULT NULL,
  `hire_profile_id` bigint(20) unsigned DEFAULT NULL,
  `job_type` varchar(24) NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `price` bigint(20) NOT NULL,
  `total_amount` bigint(20) NOT NULL,
  `sessions_count` smallint(5) unsigned NOT NULL DEFAULT 1,
  `session_duration_minutes` smallint(5) unsigned DEFAULT NULL,
  `estimated_hours` decimal(5,2) DEFAULT NULL,
  `max_hours` decimal(5,2) DEFAULT NULL,
  `recurrence` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`recurrence`)),
  `scheduled_start_at` timestamp NULL DEFAULT NULL,
  `scheduled_end_at` timestamp NULL DEFAULT NULL,
  `settlement_plan` varchar(16) NOT NULL DEFAULT 'per_session',
  `milestone_size` smallint(5) unsigned DEFAULT NULL,
  `cancellation_hours` smallint(5) unsigned NOT NULL DEFAULT 24,
  `terms` text DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'pending',
  `supersedes_offer_id` bigint(20) unsigned DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `accepted_at` timestamp NULL DEFAULT NULL,
  `accepted_by` bigint(20) unsigned DEFAULT NULL,
  `rejected_at` timestamp NULL DEFAULT NULL,
  `rejection_reason` varchar(191) DEFAULT NULL,
  `withdrawn_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `accepted_request_id` bigint(20) unsigned GENERATED ALWAYS AS (case when `status` = 'accepted' then `request_id` end) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `hire_offers_message_id_unique` (`message_id`),
  UNIQUE KEY `uq_hire_offers_one_accepted` (`accepted_request_id`),
  KEY `idx_hire_offers_request` (`request_id`,`status`,`id`),
  KEY `idx_hire_offers_conversation` (`conversation_id`,`id`),
  KEY `idx_hire_offers_professional` (`professional_id`,`status`),
  KEY `idx_hire_offers_expiry` (`status`,`expires_at`),
  KEY `hire_offers_supersedes_offer_id_index` (`supersedes_offer_id`),
  KEY `hire_offers_created_by_foreign` (`created_by`),
  KEY `hire_offers_hire_profile_id_foreign` (`hire_profile_id`),
  KEY `hire_offers_accepted_by_foreign` (`accepted_by`),
  CONSTRAINT `hire_offers_accepted_by_foreign` FOREIGN KEY (`accepted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hire_offers_conversation_id_foreign` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hire_offers_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hire_offers_hire_profile_id_foreign` FOREIGN KEY (`hire_profile_id`) REFERENCES `hire_profiles` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hire_offers_message_id_foreign` FOREIGN KEY (`message_id`) REFERENCES `messages` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hire_offers_professional_id_foreign` FOREIGN KEY (`professional_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hire_offers_request_id_foreign` FOREIGN KEY (`request_id`) REFERENCES `hire_service_requests` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hire_offers_supersedes_offer_id_foreign` FOREIGN KEY (`supersedes_offer_id`) REFERENCES `hire_offers` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `hire_professions`
--

DROP TABLE IF EXISTS `hire_professions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `hire_professions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(50) NOT NULL,
  `name_en` varchar(80) NOT NULL,
  `name_mm` varchar(120) DEFAULT NULL,
  `icon` varchar(50) DEFAULT NULL,
  `group` varchar(50) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `requires_license` tinyint(1) NOT NULL DEFAULT 0,
  `commission_bps` smallint(5) unsigned DEFAULT NULL,
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `hire_professions_code_unique` (`code`),
  KEY `hire_professions_is_active_sort_order_index` (`is_active`,`sort_order`),
  KEY `hire_professions_group_index` (`group`)
) ENGINE=InnoDB AUTO_INCREMENT=20 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `hire_profiles`
--

DROP TABLE IF EXISTS `hire_profiles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `hire_profiles` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `provider_type` varchar(20) NOT NULL DEFAULT 'individual',
  `profession` varchar(30) NOT NULL,
  `headline` varchar(120) NOT NULL,
  `bio` text DEFAULT NULL,
  `business_name` varchar(160) DEFAULT NULL,
  `license_number` varchar(80) DEFAULT NULL,
  `credentials` text DEFAULT NULL,
  `hourly_rate` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `experience_years` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `service_radius_km` smallint(5) unsigned NOT NULL DEFAULT 10,
  `base_address` varchar(255) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `is_online` tinyint(1) NOT NULL DEFAULT 0,
  `available_now` tinyint(1) NOT NULL DEFAULT 1,
  `status` varchar(15) NOT NULL DEFAULT 'pending',
  `rejection_reason` varchar(255) DEFAULT NULL,
  `rating_avg` decimal(3,2) NOT NULL DEFAULT 5.00,
  `ratings_count` int(10) unsigned NOT NULL DEFAULT 0,
  `jobs_completed` int(10) unsigned NOT NULL DEFAULT 0,
  `cancelled_jobs` int(10) unsigned NOT NULL DEFAULT 0,
  `total_earnings` bigint(20) NOT NULL DEFAULT 0,
  `location_updated_at` timestamp NULL DEFAULT NULL,
  `last_online_at` timestamp NULL DEFAULT NULL,
  `approved_at` timestamp NULL DEFAULT NULL,
  `rejected_at` timestamp NULL DEFAULT NULL,
  `suspended_at` timestamp NULL DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `commission_bps` smallint(5) unsigned DEFAULT NULL,
  `jobs_blocked_at` timestamp NULL DEFAULT NULL,
  `jobs_blocked_reason` varchar(191) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `hire_profiles_user_id_unique` (`user_id`),
  KEY `hire_profiles_profession_status_is_online_index` (`profession`,`status`,`is_online`),
  KEY `hire_profiles_status_rating_avg_index` (`status`,`rating_avg`),
  KEY `hire_profiles_latitude_longitude_index` (`latitude`,`longitude`),
  CONSTRAINT `hire_profiles_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `hire_request_events`
--

DROP TABLE IF EXISTS `hire_request_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `hire_request_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `service_request_id` bigint(20) unsigned NOT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `type` varchar(30) NOT NULL,
  `message` varchar(255) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`data`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `session_id` bigint(20) unsigned DEFAULT NULL,
  `correlation_id` char(26) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `hire_request_events_actor_id_foreign` (`actor_id`),
  KEY `hire_request_events_service_request_id_id_index` (`service_request_id`,`id`),
  KEY `idx_hire_events_session` (`session_id`,`id`),
  CONSTRAINT `hire_request_events_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hire_request_events_service_request_id_foreign` FOREIGN KEY (`service_request_id`) REFERENCES `hire_service_requests` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hire_request_events_session_id_foreign` FOREIGN KEY (`session_id`) REFERENCES `hire_job_sessions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `hire_reviews`
--

DROP TABLE IF EXISTS `hire_reviews`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `hire_reviews` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `service_request_id` bigint(20) unsigned NOT NULL,
  `customer_id` bigint(20) unsigned NOT NULL,
  `professional_id` bigint(20) unsigned NOT NULL,
  `rating` tinyint(3) unsigned NOT NULL,
  `comment` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `invoice_id` bigint(20) unsigned DEFAULT NULL,
  `session_id` bigint(20) unsigned DEFAULT NULL,
  `reviewer_role` varchar(16) NOT NULL DEFAULT 'customer',
  `tags` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`tags`)),
  `dimensions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`dimensions`)),
  `is_public` tinyint(1) NOT NULL DEFAULT 1,
  `professional_reply` text DEFAULT NULL,
  `replied_at` timestamp NULL DEFAULT NULL,
  `hidden_at` timestamp NULL DEFAULT NULL,
  `hidden_by` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `hire_reviews_invoice_id_unique` (`invoice_id`),
  KEY `hire_reviews_customer_id_foreign` (`customer_id`),
  KEY `hire_reviews_professional_id_created_at_index` (`professional_id`,`created_at`),
  KEY `hire_reviews_service_request_id_index` (`service_request_id`),
  KEY `idx_hire_reviews_professional_rating` (`professional_id`,`rating`,`created_at`),
  KEY `idx_hire_reviews_tags` (`professional_id`,`created_at`),
  KEY `hire_reviews_session_id_foreign` (`session_id`),
  KEY `hire_reviews_hidden_by_foreign` (`hidden_by`),
  CONSTRAINT `hire_reviews_customer_id_foreign` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hire_reviews_hidden_by_foreign` FOREIGN KEY (`hidden_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hire_reviews_invoice_id_foreign` FOREIGN KEY (`invoice_id`) REFERENCES `hire_invoices` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hire_reviews_professional_id_foreign` FOREIGN KEY (`professional_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hire_reviews_service_request_id_foreign` FOREIGN KEY (`service_request_id`) REFERENCES `hire_service_requests` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hire_reviews_session_id_foreign` FOREIGN KEY (`session_id`) REFERENCES `hire_job_sessions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `hire_service_requests`
--

DROP TABLE IF EXISTS `hire_service_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `hire_service_requests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(20) NOT NULL,
  `customer_id` bigint(20) unsigned NOT NULL,
  `professional_id` bigint(20) unsigned DEFAULT NULL,
  `team_id` bigint(20) unsigned DEFAULT NULL,
  `hire_profile_id` bigint(20) unsigned DEFAULT NULL,
  `accepted_bid_id` bigint(20) unsigned DEFAULT NULL,
  `profession` varchar(30) NOT NULL,
  `title` varchar(160) NOT NULL,
  `description` text NOT NULL,
  `budget_type` varchar(10) NOT NULL DEFAULT 'fixed',
  `budget_min` bigint(20) DEFAULT NULL,
  `budget_max` bigint(20) DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `urgency` varchar(10) NOT NULL DEFAULT 'flexible',
  `scheduled_at` timestamp NULL DEFAULT NULL,
  `address` varchar(255) NOT NULL,
  `latitude` decimal(10,7) NOT NULL,
  `longitude` decimal(10,7) NOT NULL,
  `status` varchar(24) NOT NULL DEFAULT 'open',
  `bidding_closes_at` timestamp NULL DEFAULT NULL,
  `payment_status` varchar(20) NOT NULL DEFAULT 'unpaid',
  `agreed_amount` bigint(20) DEFAULT NULL,
  `started_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `cancelled_by` varchar(16) DEFAULT NULL,
  `cancellation_reason` varchar(255) DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `job_type` varchar(24) DEFAULT NULL,
  `posting_fee` bigint(20) NOT NULL DEFAULT 0,
  `posting_fee_payment_id` bigint(20) unsigned DEFAULT NULL,
  `posting_fee_refunded_at` timestamp NULL DEFAULT NULL,
  `payment_timing` varchar(12) NOT NULL DEFAULT 'postpaid',
  `accepted_offer_id` bigint(20) unsigned DEFAULT NULL,
  `conversation_id` bigint(20) unsigned DEFAULT NULL,
  `active_session_id` bigint(20) unsigned DEFAULT NULL,
  `agreed_at` timestamp NULL DEFAULT NULL,
  `locked_at` timestamp NULL DEFAULT NULL,
  `sessions_total` smallint(5) unsigned NOT NULL DEFAULT 0,
  `sessions_settled` smallint(5) unsigned NOT NULL DEFAULT 0,
  `rating_due` tinyint(1) NOT NULL DEFAULT 0,
  `expires_at` timestamp NULL DEFAULT NULL,
  `agreed_terms` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`agreed_terms`)),
  `last_activity_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `hire_service_requests_code_unique` (`code`),
  UNIQUE KEY `hire_service_requests_accepted_offer_id_unique` (`accepted_offer_id`),
  KEY `hire_service_requests_hire_profile_id_foreign` (`hire_profile_id`),
  KEY `hire_service_requests_status_profession_created_at_index` (`status`,`profession`,`created_at`),
  KEY `hire_service_requests_customer_id_status_index` (`customer_id`,`status`),
  KEY `hire_service_requests_professional_id_status_index` (`professional_id`,`status`),
  KEY `idx_hire_requests_expiry` (`status`,`expires_at`),
  KEY `hire_service_requests_posting_fee_payment_id_foreign` (`posting_fee_payment_id`),
  KEY `hire_service_requests_conversation_id_foreign` (`conversation_id`),
  KEY `hire_service_requests_active_session_id_foreign` (`active_session_id`),
  KEY `hire_service_requests_team_id_status_index` (`team_id`,`status`),
  CONSTRAINT `hire_service_requests_accepted_offer_id_foreign` FOREIGN KEY (`accepted_offer_id`) REFERENCES `hire_offers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hire_service_requests_active_session_id_foreign` FOREIGN KEY (`active_session_id`) REFERENCES `hire_job_sessions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hire_service_requests_conversation_id_foreign` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hire_service_requests_customer_id_foreign` FOREIGN KEY (`customer_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `hire_service_requests_hire_profile_id_foreign` FOREIGN KEY (`hire_profile_id`) REFERENCES `hire_profiles` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hire_service_requests_posting_fee_payment_id_foreign` FOREIGN KEY (`posting_fee_payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hire_service_requests_professional_id_foreign` FOREIGN KEY (`professional_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `hire_service_requests_team_id_foreign` FOREIGN KEY (`team_id`) REFERENCES `job_teams` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `idempotency_keys`
--

DROP TABLE IF EXISTS `idempotency_keys`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `idempotency_keys` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `scope` varchar(191) NOT NULL,
  `key` varchar(128) NOT NULL,
  `request_hash` char(64) NOT NULL,
  `response_code` smallint(5) unsigned DEFAULT NULL,
  `response_body` mediumtext DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idempotency_keys_user_id_scope_key_unique` (`user_id`,`scope`,`key`),
  KEY `idempotency_keys_completed_at_index` (`completed_at`),
  CONSTRAINT `idempotency_keys_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `import_jobs`
--

DROP TABLE IF EXISTS `import_jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `import_jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `app` varchar(40) DEFAULT NULL,
  `subject_type` varchar(40) NOT NULL,
  `file_disk` varchar(40) NOT NULL DEFAULT 'local',
  `file_path` varchar(500) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `total_rows` int(10) unsigned NOT NULL DEFAULT 0,
  `processed_rows` int(10) unsigned NOT NULL DEFAULT 0,
  `failed_rows` int(10) unsigned NOT NULL DEFAULT 0,
  `error_report` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`error_report`)),
  `started_by_member_id` bigint(20) unsigned DEFAULT NULL,
  `started_at` timestamp NULL DEFAULT NULL,
  `finished_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `import_jobs_started_by_member_id_foreign` (`started_by_member_id`),
  KEY `import_jobs_lookup_index` (`workspace_id`,`subject_type`,`status`),
  CONSTRAINT `import_jobs_started_by_member_id_foreign` FOREIGN KEY (`started_by_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `import_jobs_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `income_profiles`
--

DROP TABLE IF EXISTS `income_profiles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `income_profiles` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `headline` varchar(120) DEFAULT NULL,
  `categories` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`categories`)),
  `is_public` tinyint(1) NOT NULL DEFAULT 0,
  `show_amounts` tinyint(1) NOT NULL DEFAULT 0,
  `monthly_goal` bigint(20) unsigned DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'ATT',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `income_profiles_user_id_unique` (`user_id`),
  KEY `income_profiles_is_public_updated_at_index` (`is_public`,`updated_at`),
  CONSTRAINT `income_profiles_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `instructor_profiles`
--

DROP TABLE IF EXISTS `instructor_profiles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `instructor_profiles` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `headline` varchar(160) DEFAULT NULL,
  `bio` text DEFAULT NULL,
  `website` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `instructor_profiles_user_id_unique` (`user_id`),
  CONSTRAINT `instructor_profiles_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `integration_credentials`
--

DROP TABLE IF EXISTS `integration_credentials`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `integration_credentials` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `integration_id` bigint(20) unsigned NOT NULL,
  `kind` varchar(20) NOT NULL DEFAULT 'api_key',
  `secret` text NOT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `rotated_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `integration_credentials_integration_index` (`integration_id`),
  CONSTRAINT `integration_credentials_integration_id_foreign` FOREIGN KEY (`integration_id`) REFERENCES `integrations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `integrations`
--

DROP TABLE IF EXISTS `integrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `integrations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `provider` varchar(60) NOT NULL,
  `name` varchar(120) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'disconnected',
  `config` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`config`)),
  `last_synced_at` timestamp NULL DEFAULT NULL,
  `connected_by_member_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `integrations_provider_unique` (`workspace_id`,`provider`),
  KEY `integrations_connected_by_member_id_foreign` (`connected_by_member_id`),
  CONSTRAINT `integrations_connected_by_member_id_foreign` FOREIGN KEY (`connected_by_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `integrations_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `inventory_transactions`
--

DROP TABLE IF EXISTS `inventory_transactions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `inventory_transactions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `vendor_id` bigint(20) unsigned DEFAULT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `product_variant_id` bigint(20) unsigned DEFAULT NULL,
  `order_id` bigint(20) unsigned DEFAULT NULL,
  `shop_return_request_id` bigint(20) unsigned DEFAULT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `type` varchar(20) NOT NULL,
  `quantity_delta` int(11) NOT NULL,
  `quantity_before` int(11) NOT NULL,
  `quantity_after` int(11) NOT NULL,
  `reason` varchar(40) DEFAULT NULL,
  `note` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `inventory_transactions_order_id_foreign` (`order_id`),
  KEY `inventory_transactions_actor_id_foreign` (`actor_id`),
  KEY `inventory_transactions_product_id_id_index` (`product_id`,`id`),
  KEY `inventory_transactions_product_variant_id_id_index` (`product_variant_id`,`id`),
  KEY `inventory_transactions_vendor_id_created_at_index` (`vendor_id`,`created_at`),
  KEY `inventory_transactions_shop_return_request_id_foreign` (`shop_return_request_id`),
  CONSTRAINT `inventory_transactions_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `inventory_transactions_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL,
  CONSTRAINT `inventory_transactions_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `inventory_transactions_product_variant_id_foreign` FOREIGN KEY (`product_variant_id`) REFERENCES `product_variants` (`id`) ON DELETE SET NULL,
  CONSTRAINT `inventory_transactions_shop_return_request_id_foreign` FOREIGN KEY (`shop_return_request_id`) REFERENCES `shop_return_requests` (`id`) ON DELETE SET NULL,
  CONSTRAINT `inventory_transactions_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_alerts`
--

DROP TABLE IF EXISTS `job_alerts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_alerts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `categories` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`categories`)),
  `employment_types` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`employment_types`)),
  `keywords` varchar(160) DEFAULT NULL,
  `remote_only` tinyint(1) NOT NULL DEFAULT 0,
  `enabled` tinyint(1) NOT NULL DEFAULT 1,
  `last_notified_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `job_alerts_user_id_unique` (`user_id`),
  CONSTRAINT `job_alerts_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_application_answers`
--

DROP TABLE IF EXISTS `job_application_answers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_application_answers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `job_application_id` bigint(20) unsigned NOT NULL,
  `job_screening_question_id` bigint(20) unsigned DEFAULT NULL,
  `prompt` varchar(200) NOT NULL,
  `type` varchar(20) NOT NULL DEFAULT 'text',
  `answer` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `job_application_answers_job_screening_question_id_foreign` (`job_screening_question_id`),
  KEY `job_application_answers_job_application_id_id_index` (`job_application_id`,`id`),
  CONSTRAINT `job_application_answers_job_application_id_foreign` FOREIGN KEY (`job_application_id`) REFERENCES `job_applications` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_application_answers_job_screening_question_id_foreign` FOREIGN KEY (`job_screening_question_id`) REFERENCES `job_screening_questions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_application_certificates`
--

DROP TABLE IF EXISTS `job_application_certificates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_application_certificates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `job_application_id` bigint(20) unsigned NOT NULL,
  `course_certificate_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `job_application_certificate_unique` (`job_application_id`,`course_certificate_id`),
  KEY `job_application_certificates_course_certificate_id_foreign` (`course_certificate_id`),
  CONSTRAINT `job_application_certificates_course_certificate_id_foreign` FOREIGN KEY (`course_certificate_id`) REFERENCES `course_certificates` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_application_certificates_job_application_id_foreign` FOREIGN KEY (`job_application_id`) REFERENCES `job_applications` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_application_events`
--

DROP TABLE IF EXISTS `job_application_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_application_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `job_application_id` bigint(20) unsigned NOT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `type` varchar(20) NOT NULL,
  `from_status` varchar(20) DEFAULT NULL,
  `to_status` varchar(20) DEFAULT NULL,
  `message` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `job_application_events_actor_id_foreign` (`actor_id`),
  KEY `job_application_events_job_application_id_created_at_index` (`job_application_id`,`created_at`),
  CONSTRAINT `job_application_events_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `job_application_events_job_application_id_foreign` FOREIGN KEY (`job_application_id`) REFERENCES `job_applications` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_applications`
--

DROP TABLE IF EXISTS `job_applications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_applications` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `job_posting_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `team_id` bigint(20) unsigned DEFAULT NULL,
  `job_share_id` bigint(20) unsigned DEFAULT NULL,
  `cover_letter` text DEFAULT NULL,
  `employer_notes` text DEFAULT NULL,
  `interview_at` timestamp NULL DEFAULT NULL,
  `interview_mode` varchar(20) DEFAULT NULL,
  `interview_location` varchar(160) DEFAULT NULL,
  `interview_notes` text DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'submitted',
  `applied_via` varchar(20) NOT NULL DEFAULT 'manual',
  `resume_path` varchar(500) DEFAULT NULL,
  `resume_name` varchar(160) DEFAULT NULL,
  `profile_snapshot` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`profile_snapshot`)),
  `tags` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`tags`)),
  `rating` tinyint(3) unsigned DEFAULT NULL,
  `status_changed_at` timestamp NULL DEFAULT NULL,
  `withdrawn_at` timestamp NULL DEFAULT NULL,
  `employer_viewed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `job_applications_job_posting_id_user_id_unique` (`job_posting_id`,`user_id`),
  KEY `job_applications_user_id_created_at_index` (`user_id`,`created_at`),
  KEY `job_applications_status_created_at_index` (`status`,`created_at`),
  KEY `job_applications_job_posting_id_employer_viewed_at_index` (`job_posting_id`,`employer_viewed_at`),
  KEY `job_applications_job_share_id_foreign` (`job_share_id`),
  KEY `job_applications_team_id_status_index` (`team_id`,`status`),
  KEY `job_applications_job_posting_id_status_index` (`job_posting_id`,`status`),
  CONSTRAINT `job_applications_job_posting_id_foreign` FOREIGN KEY (`job_posting_id`) REFERENCES `job_postings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_applications_job_share_id_foreign` FOREIGN KEY (`job_share_id`) REFERENCES `job_shares` (`id`) ON DELETE SET NULL,
  CONSTRAINT `job_applications_team_id_foreign` FOREIGN KEY (`team_id`) REFERENCES `job_teams` (`id`) ON DELETE SET NULL,
  CONSTRAINT `job_applications_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_batches`
--

DROP TABLE IF EXISTS `job_batches`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_batches` (
  `id` varchar(255) NOT NULL,
  `name` varchar(255) NOT NULL,
  `total_jobs` int(11) NOT NULL,
  `pending_jobs` int(11) NOT NULL,
  `failed_jobs` int(11) NOT NULL,
  `failed_job_ids` longtext NOT NULL,
  `options` mediumtext DEFAULT NULL,
  `cancelled_at` int(11) DEFAULT NULL,
  `created_at` int(11) NOT NULL,
  `finished_at` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_candidate_educations`
--

DROP TABLE IF EXISTS `job_candidate_educations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_candidate_educations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `job_candidate_profile_id` bigint(20) unsigned NOT NULL,
  `school` varchar(160) NOT NULL,
  `degree` varchar(120) DEFAULT NULL,
  `field` varchar(140) DEFAULT NULL,
  `start_year` smallint(5) unsigned DEFAULT NULL,
  `end_year` smallint(5) unsigned DEFAULT NULL,
  `description` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `job_candidate_educations_job_candidate_profile_id_end_year_index` (`job_candidate_profile_id`,`end_year`),
  CONSTRAINT `job_candidate_educations_job_candidate_profile_id_foreign` FOREIGN KEY (`job_candidate_profile_id`) REFERENCES `job_candidate_profiles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_candidate_experiences`
--

DROP TABLE IF EXISTS `job_candidate_experiences`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_candidate_experiences` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `job_candidate_profile_id` bigint(20) unsigned NOT NULL,
  `title` varchar(140) NOT NULL,
  `company` varchar(160) NOT NULL,
  `job_company_id` bigint(20) unsigned DEFAULT NULL,
  `location` varchar(120) DEFAULT NULL,
  `starts_at` date NOT NULL,
  `ends_at` date DEFAULT NULL,
  `is_current` tinyint(1) NOT NULL DEFAULT 0,
  `description` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `job_cand_exp_profile_starts_at_index` (`job_candidate_profile_id`,`starts_at`),
  KEY `job_candidate_experiences_job_company_id_index` (`job_company_id`),
  CONSTRAINT `job_candidate_experiences_job_candidate_profile_id_foreign` FOREIGN KEY (`job_candidate_profile_id`) REFERENCES `job_candidate_profiles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_candidate_experiences_job_company_id_foreign` FOREIGN KEY (`job_company_id`) REFERENCES `job_companies` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_candidate_profiles`
--

DROP TABLE IF EXISTS `job_candidate_profiles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_candidate_profiles` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `headline` varchar(140) DEFAULT NULL,
  `location` varchar(120) DEFAULT NULL,
  `about` text DEFAULT NULL,
  `skills` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`skills`)),
  `links` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`links`)),
  `resume_path` varchar(500) DEFAULT NULL,
  `resume_name` varchar(160) DEFAULT NULL,
  `resume_uploaded_at` timestamp NULL DEFAULT NULL,
  `open_to_work` tinyint(1) NOT NULL DEFAULT 0,
  `open_to_categories` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`open_to_categories`)),
  `open_to_types` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`open_to_types`)),
  `open_to_workplaces` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`open_to_workplaces`)),
  `salary_expectation_min` bigint(20) unsigned DEFAULT NULL,
  `salary_expectation_max` bigint(20) unsigned DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `is_discoverable` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `job_candidate_profiles_user_id_unique` (`user_id`),
  KEY `job_candidate_profiles_open_to_work_is_discoverable_index` (`open_to_work`,`is_discoverable`),
  CONSTRAINT `job_candidate_profiles_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_companies`
--

DROP TABLE IF EXISTS `job_companies`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_companies` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(160) NOT NULL,
  `slug` varchar(180) NOT NULL,
  `tagline` varchar(180) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `logo_path` varchar(500) DEFAULT NULL,
  `cover_path` varchar(500) DEFAULT NULL,
  `website_url` varchar(500) DEFAULT NULL,
  `industry` varchar(60) DEFAULT NULL,
  `company_size` varchar(30) NOT NULL DEFAULT 'unknown',
  `headquarters` varchar(120) DEFAULT NULL,
  `founded_year` smallint(5) unsigned DEFAULT NULL,
  `specialties` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`specialties`)),
  `business_id` bigint(20) unsigned DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `verified_at` timestamp NULL DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `job_companies_slug_unique` (`slug`),
  KEY `job_companies_business_id_foreign` (`business_id`),
  KEY `job_companies_created_by_foreign` (`created_by`),
  KEY `job_companies_is_active_name_index` (`is_active`,`name`),
  KEY `job_companies_is_active_industry_index` (`is_active`,`industry`),
  CONSTRAINT `job_companies_business_id_foreign` FOREIGN KEY (`business_id`) REFERENCES `businesses` (`id`) ON DELETE SET NULL,
  CONSTRAINT `job_companies_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_company_follows`
--

DROP TABLE IF EXISTS `job_company_follows`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_company_follows` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `job_company_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `notify` tinyint(1) NOT NULL DEFAULT 1,
  `last_notified_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `job_company_follows_job_company_id_user_id_unique` (`job_company_id`,`user_id`),
  KEY `job_company_follows_user_id_created_at_index` (`user_id`,`created_at`),
  CONSTRAINT `job_company_follows_job_company_id_foreign` FOREIGN KEY (`job_company_id`) REFERENCES `job_companies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_company_follows_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_postings`
--

DROP TABLE IF EXISTS `job_postings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_postings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `business_id` bigint(20) unsigned DEFAULT NULL,
  `title` varchar(160) NOT NULL,
  `slug` varchar(180) NOT NULL,
  `company` varchar(160) NOT NULL,
  `job_company_id` bigint(20) unsigned DEFAULT NULL,
  `category` varchar(40) NOT NULL DEFAULT 'other',
  `location` varchar(120) DEFAULT NULL,
  `employment_type` varchar(30) NOT NULL DEFAULT 'full_time',
  `description` text DEFAULT NULL,
  `requirements` text DEFAULT NULL,
  `skills` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`skills`)),
  `salary_min` bigint(20) unsigned DEFAULT NULL,
  `salary_max` bigint(20) unsigned DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `is_remote` tinyint(1) NOT NULL DEFAULT 0,
  `workplace_type` varchar(20) NOT NULL DEFAULT 'onsite',
  `seniority_level` varchar(30) DEFAULT NULL,
  `easy_apply` tinyint(1) NOT NULL DEFAULT 0,
  `resume_required` tinyint(1) NOT NULL DEFAULT 0,
  `contact_email` varchar(160) DEFAULT NULL,
  `contact_phone` varchar(40) DEFAULT NULL,
  `apply_url` varchar(500) DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `featured_until` timestamp NULL DEFAULT NULL,
  `renewed_at` timestamp NULL DEFAULT NULL,
  `expiry_reminder_sent_at` timestamp NULL DEFAULT NULL,
  `views_count` int(10) unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `fee_paid` bigint(20) unsigned NOT NULL DEFAULT 0,
  `payment_id` bigint(20) unsigned DEFAULT NULL,
  `position` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `job_postings_slug_unique` (`slug`),
  KEY `job_postings_is_active_position_index` (`is_active`,`position`),
  KEY `job_postings_is_active_category_index` (`is_active`,`category`),
  KEY `job_postings_is_active_is_featured_index` (`is_active`,`is_featured`),
  KEY `job_postings_payment_id_foreign` (`payment_id`),
  KEY `job_postings_user_id_created_at_index` (`user_id`,`created_at`),
  KEY `job_postings_is_active_expires_at_index` (`is_active`,`expires_at`),
  KEY `job_postings_business_id_foreign` (`business_id`),
  KEY `job_postings_job_company_id_foreign` (`job_company_id`),
  KEY `job_postings_is_active_job_company_id_index` (`is_active`,`job_company_id`),
  KEY `job_postings_is_active_workplace_type_index` (`is_active`,`workplace_type`),
  KEY `job_postings_is_active_seniority_level_index` (`is_active`,`seniority_level`),
  CONSTRAINT `job_postings_business_id_foreign` FOREIGN KEY (`business_id`) REFERENCES `businesses` (`id`) ON DELETE SET NULL,
  CONSTRAINT `job_postings_job_company_id_foreign` FOREIGN KEY (`job_company_id`) REFERENCES `job_companies` (`id`) ON DELETE SET NULL,
  CONSTRAINT `job_postings_payment_id_foreign` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `job_postings_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_recent_views`
--

DROP TABLE IF EXISTS `job_recent_views`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_recent_views` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `job_posting_id` bigint(20) unsigned NOT NULL,
  `viewed_at` timestamp NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `job_recent_views_user_id_job_posting_id_unique` (`user_id`,`job_posting_id`),
  KEY `job_recent_views_job_posting_id_viewed_at_index` (`job_posting_id`,`viewed_at`),
  CONSTRAINT `job_recent_views_job_posting_id_foreign` FOREIGN KEY (`job_posting_id`) REFERENCES `job_postings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_recent_views_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_saved_searches`
--

DROP TABLE IF EXISTS `job_saved_searches`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_saved_searches` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `label` varchar(120) DEFAULT NULL,
  `signature` char(64) NOT NULL,
  `filters` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`filters`)),
  `notify` tinyint(1) NOT NULL DEFAULT 0,
  `last_seen_at` timestamp NULL DEFAULT NULL,
  `last_notified_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `job_saved_searches_user_id_signature_unique` (`user_id`,`signature`),
  KEY `job_saved_searches_notify_last_notified_at_index` (`notify`,`last_notified_at`),
  CONSTRAINT `job_saved_searches_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_screening_questions`
--

DROP TABLE IF EXISTS `job_screening_questions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_screening_questions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `job_posting_id` bigint(20) unsigned NOT NULL,
  `prompt` varchar(200) NOT NULL,
  `type` varchar(20) NOT NULL DEFAULT 'text',
  `options` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`options`)),
  `required` tinyint(1) NOT NULL DEFAULT 1,
  `position` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `job_screening_questions_job_posting_id_position_index` (`job_posting_id`,`position`),
  CONSTRAINT `job_screening_questions_job_posting_id_foreign` FOREIGN KEY (`job_posting_id`) REFERENCES `job_postings` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_share_rewards`
--

DROP TABLE IF EXISTS `job_share_rewards`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_share_rewards` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `job_share_id` bigint(20) unsigned NOT NULL,
  `job_application_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `role` varchar(20) NOT NULL,
  `amount` bigint(20) unsigned NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'ATT',
  `status` varchar(20) NOT NULL DEFAULT 'paid',
  `wallet_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `paid_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `job_share_rewards_job_application_id_user_id_unique` (`job_application_id`,`user_id`),
  KEY `job_share_rewards_wallet_transaction_id_foreign` (`wallet_transaction_id`),
  KEY `job_share_rewards_user_id_paid_at_index` (`user_id`,`paid_at`),
  KEY `job_share_rewards_job_share_id_paid_at_index` (`job_share_id`,`paid_at`),
  CONSTRAINT `job_share_rewards_job_application_id_foreign` FOREIGN KEY (`job_application_id`) REFERENCES `job_applications` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_share_rewards_job_share_id_foreign` FOREIGN KEY (`job_share_id`) REFERENCES `job_shares` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_share_rewards_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_share_rewards_wallet_transaction_id_foreign` FOREIGN KEY (`wallet_transaction_id`) REFERENCES `wallet_transactions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_shares`
--

DROP TABLE IF EXISTS `job_shares`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_shares` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `uuid` char(26) NOT NULL,
  `job_posting_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `team_id` bigint(20) unsigned DEFAULT NULL,
  `channel` varchar(20) DEFAULT NULL,
  `note` varchar(280) DEFAULT NULL,
  `clicks_count` int(10) unsigned NOT NULL DEFAULT 0,
  `applications_count` int(10) unsigned NOT NULL DEFAULT 0,
  `hires_count` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `job_shares_uuid_unique` (`uuid`),
  KEY `job_shares_job_posting_id_user_id_index` (`job_posting_id`,`user_id`),
  KEY `job_shares_user_id_created_at_index` (`user_id`,`created_at`),
  KEY `job_shares_team_id_created_at_index` (`team_id`,`created_at`),
  CONSTRAINT `job_shares_job_posting_id_foreign` FOREIGN KEY (`job_posting_id`) REFERENCES `job_postings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_shares_team_id_foreign` FOREIGN KEY (`team_id`) REFERENCES `job_teams` (`id`) ON DELETE SET NULL,
  CONSTRAINT `job_shares_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_team_earnings`
--

DROP TABLE IF EXISTS `job_team_earnings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_team_earnings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `team_id` bigint(20) unsigned NOT NULL,
  `engagement_id` bigint(20) unsigned DEFAULT NULL,
  `invoice_id` bigint(20) unsigned DEFAULT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `role` varchar(20) NOT NULL DEFAULT 'member',
  `bps` smallint(5) unsigned NOT NULL DEFAULT 0,
  `amount` bigint(20) unsigned NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'MMK',
  `status` varchar(20) NOT NULL DEFAULT 'paid',
  `wallet_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `paid_at` timestamp NULL DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `job_team_earnings_invoice_id_user_id_unique` (`invoice_id`,`user_id`),
  KEY `job_team_earnings_engagement_id_foreign` (`engagement_id`),
  KEY `job_team_earnings_wallet_transaction_id_foreign` (`wallet_transaction_id`),
  KEY `job_team_earnings_team_id_status_index` (`team_id`,`status`),
  KEY `job_team_earnings_user_id_status_index` (`user_id`,`status`),
  CONSTRAINT `job_team_earnings_engagement_id_foreign` FOREIGN KEY (`engagement_id`) REFERENCES `job_team_engagements` (`id`) ON DELETE SET NULL,
  CONSTRAINT `job_team_earnings_invoice_id_foreign` FOREIGN KEY (`invoice_id`) REFERENCES `hire_invoices` (`id`) ON DELETE SET NULL,
  CONSTRAINT `job_team_earnings_team_id_foreign` FOREIGN KEY (`team_id`) REFERENCES `job_teams` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_team_earnings_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_team_earnings_wallet_transaction_id_foreign` FOREIGN KEY (`wallet_transaction_id`) REFERENCES `wallet_transactions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_team_engagements`
--

DROP TABLE IF EXISTS `job_team_engagements`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_team_engagements` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `uuid` char(26) NOT NULL,
  `team_id` bigint(20) unsigned NOT NULL,
  `job_posting_id` bigint(20) unsigned DEFAULT NULL,
  `hire_request_id` bigint(20) unsigned DEFAULT NULL,
  `hire_bid_id` bigint(20) unsigned DEFAULT NULL,
  `job_application_id` bigint(20) unsigned DEFAULT NULL,
  `lead_user_id` bigint(20) unsigned NOT NULL,
  `applied_by` bigint(20) unsigned DEFAULT NULL,
  `kind` varchar(12) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'applied',
  `message` text DEFAULT NULL,
  `proposed_amount` bigint(20) unsigned DEFAULT NULL,
  `agreed_amount` bigint(20) unsigned DEFAULT NULL,
  `currency` char(3) NOT NULL DEFAULT 'MMK',
  `payout_plan` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`payout_plan`)),
  `gross` bigint(20) unsigned DEFAULT NULL,
  `platform_fee` bigint(20) unsigned DEFAULT NULL,
  `net` bigint(20) unsigned DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `applied_at` timestamp NULL DEFAULT NULL,
  `accepted_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `withdrawn_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `job_team_engagements_uuid_unique` (`uuid`),
  KEY `job_team_engagements_hire_bid_id_foreign` (`hire_bid_id`),
  KEY `job_team_engagements_applied_by_foreign` (`applied_by`),
  KEY `job_team_engagements_team_id_status_index` (`team_id`,`status`),
  KEY `job_team_engagements_job_posting_id_status_index` (`job_posting_id`,`status`),
  KEY `job_team_engagements_hire_request_id_status_index` (`hire_request_id`,`status`),
  KEY `job_team_engagements_lead_user_id_status_index` (`lead_user_id`,`status`),
  KEY `job_team_engagements_job_application_id_foreign` (`job_application_id`),
  CONSTRAINT `job_team_engagements_applied_by_foreign` FOREIGN KEY (`applied_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `job_team_engagements_hire_bid_id_foreign` FOREIGN KEY (`hire_bid_id`) REFERENCES `hire_bids` (`id`) ON DELETE SET NULL,
  CONSTRAINT `job_team_engagements_hire_request_id_foreign` FOREIGN KEY (`hire_request_id`) REFERENCES `hire_service_requests` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_team_engagements_job_application_id_foreign` FOREIGN KEY (`job_application_id`) REFERENCES `job_applications` (`id`) ON DELETE SET NULL,
  CONSTRAINT `job_team_engagements_job_posting_id_foreign` FOREIGN KEY (`job_posting_id`) REFERENCES `job_postings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_team_engagements_lead_user_id_foreign` FOREIGN KEY (`lead_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_team_engagements_team_id_foreign` FOREIGN KEY (`team_id`) REFERENCES `job_teams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_team_members`
--

DROP TABLE IF EXISTS `job_team_members`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_team_members` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `team_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `role` varchar(10) NOT NULL DEFAULT 'member',
  `title` varchar(80) DEFAULT NULL,
  `skills` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`skills`)),
  `availability` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`availability`)),
  `hourly_rate` bigint(20) unsigned DEFAULT NULL,
  `payout_bps` smallint(5) unsigned NOT NULL DEFAULT 0,
  `is_public` tinyint(1) NOT NULL DEFAULT 1,
  `completed_count` int(10) unsigned NOT NULL DEFAULT 0,
  `status` varchar(10) NOT NULL DEFAULT 'active',
  `joined_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `job_team_members_team_id_user_id_unique` (`team_id`,`user_id`),
  KEY `job_team_members_user_id_status_index` (`user_id`,`status`),
  KEY `job_team_members_team_id_status_index` (`team_id`,`status`),
  CONSTRAINT `job_team_members_team_id_foreign` FOREIGN KEY (`team_id`) REFERENCES `job_teams` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_team_members_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_team_reviews`
--

DROP TABLE IF EXISTS `job_team_reviews`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_team_reviews` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `uuid` char(26) NOT NULL,
  `team_id` bigint(20) unsigned NOT NULL,
  `engagement_id` bigint(20) unsigned DEFAULT NULL,
  `job_posting_id` bigint(20) unsigned DEFAULT NULL,
  `invoice_id` bigint(20) unsigned DEFAULT NULL,
  `author_id` bigint(20) unsigned NOT NULL,
  `rating` tinyint(3) unsigned NOT NULL,
  `work_quality` tinyint(3) unsigned DEFAULT NULL,
  `timeliness` tinyint(3) unsigned DEFAULT NULL,
  `communication` tinyint(3) unsigned DEFAULT NULL,
  `comment` text DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'published',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `job_team_reviews_uuid_unique` (`uuid`),
  UNIQUE KEY `job_team_reviews_engagement_id_author_id_unique` (`engagement_id`,`author_id`),
  KEY `job_team_reviews_job_posting_id_foreign` (`job_posting_id`),
  KEY `job_team_reviews_invoice_id_foreign` (`invoice_id`),
  KEY `job_team_reviews_team_id_status_index` (`team_id`,`status`),
  KEY `job_team_reviews_author_id_created_at_index` (`author_id`,`created_at`),
  CONSTRAINT `job_team_reviews_author_id_foreign` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_team_reviews_engagement_id_foreign` FOREIGN KEY (`engagement_id`) REFERENCES `job_team_engagements` (`id`) ON DELETE SET NULL,
  CONSTRAINT `job_team_reviews_invoice_id_foreign` FOREIGN KEY (`invoice_id`) REFERENCES `hire_invoices` (`id`) ON DELETE SET NULL,
  CONSTRAINT `job_team_reviews_job_posting_id_foreign` FOREIGN KEY (`job_posting_id`) REFERENCES `job_postings` (`id`) ON DELETE SET NULL,
  CONSTRAINT `job_team_reviews_team_id_foreign` FOREIGN KEY (`team_id`) REFERENCES `job_teams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `job_teams`
--

DROP TABLE IF EXISTS `job_teams`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_teams` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `uuid` char(26) NOT NULL,
  `slug` varchar(140) DEFAULT NULL,
  `owner_id` bigint(20) unsigned NOT NULL,
  `name` varchar(80) NOT NULL,
  `profession` varchar(60) NOT NULL,
  `headline` varchar(160) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `about` text DEFAULT NULL,
  `skills` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`skills`)),
  `languages` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`languages`)),
  `service_area` varchar(160) DEFAULT NULL,
  `city` varchar(80) DEFAULT NULL,
  `country_code` char(2) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `availability` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`availability`)),
  `min_rate` bigint(20) unsigned DEFAULT NULL,
  `max_rate` bigint(20) unsigned DEFAULT NULL,
  `currency` char(3) NOT NULL DEFAULT 'MMK',
  `avatar_url` varchar(255) DEFAULT NULL,
  `cover_url` varchar(255) DEFAULT NULL,
  `invite_code` varchar(12) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `visibility` varchar(20) NOT NULL DEFAULT 'public',
  `is_verified` tinyint(1) NOT NULL DEFAULT 0,
  `verified_at` timestamp NULL DEFAULT NULL,
  `verified_by` bigint(20) unsigned DEFAULT NULL,
  `suspended_at` timestamp NULL DEFAULT NULL,
  `suspension_reason` varchar(255) DEFAULT NULL,
  `rating_avg` decimal(3,2) NOT NULL DEFAULT 0.00,
  `reviews_count` int(10) unsigned NOT NULL DEFAULT 0,
  `completed_engagements` int(10) unsigned NOT NULL DEFAULT 0,
  `total_earnings` bigint(20) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `job_teams_uuid_unique` (`uuid`),
  UNIQUE KEY `job_teams_invite_code_unique` (`invite_code`),
  UNIQUE KEY `job_teams_slug_unique` (`slug`),
  KEY `job_teams_owner_id_foreign` (`owner_id`),
  KEY `job_teams_is_active_profession_index` (`is_active`,`profession`),
  KEY `job_teams_is_active_created_at_index` (`is_active`,`created_at`),
  KEY `job_teams_verified_by_foreign` (`verified_by`),
  CONSTRAINT `job_teams_owner_id_foreign` FOREIGN KEY (`owner_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `job_teams_verified_by_foreign` FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `jobs`
--

DROP TABLE IF EXISTS `jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `queue` varchar(255) NOT NULL,
  `payload` longtext NOT NULL,
  `attempts` tinyint(3) unsigned NOT NULL,
  `reserved_at` int(10) unsigned DEFAULT NULL,
  `available_at` int(10) unsigned NOT NULL,
  `created_at` int(10) unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `jobs_queue_index` (`queue`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `ledger_periods`
--

DROP TABLE IF EXISTS `ledger_periods`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `ledger_periods` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `label` varchar(255) NOT NULL,
  `starts_at` datetime NOT NULL,
  `ends_at` datetime NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'closed',
  `total_credits` bigint(20) NOT NULL DEFAULT 0,
  `total_debits` bigint(20) NOT NULL DEFAULT 0,
  `trial_balance` bigint(20) NOT NULL DEFAULT 0,
  `entry_count` int(10) unsigned NOT NULL DEFAULT 0,
  `wallet_count` int(10) unsigned NOT NULL DEFAULT 0,
  `closed_at` timestamp NULL DEFAULT NULL,
  `closed_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ledger_periods_range_unique` (`starts_at`,`ends_at`),
  KEY `ledger_periods_status_index` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `ledger_reconciliations`
--

DROP TABLE IF EXISTS `ledger_reconciliations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `ledger_reconciliations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `provider` varchar(40) NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'ATT',
  `provider_amount` bigint(20) NOT NULL DEFAULT 0,
  `ledger_amount` bigint(20) NOT NULL DEFAULT 0,
  `variance` bigint(20) NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'matched',
  `payment_count` int(10) unsigned NOT NULL DEFAULT 0,
  `details` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`details`)),
  `reconciled_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ledger_recon_provider_at_index` (`provider`,`reconciled_at`),
  KEY `ledger_recon_status_index` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `live_matches`
--

DROP TABLE IF EXISTS `live_matches`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `live_matches` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(180) NOT NULL,
  `title` varchar(200) NOT NULL,
  `title_myanmar` varchar(200) DEFAULT NULL,
  `sport` varchar(30) NOT NULL DEFAULT 'other',
  `competition` varchar(160) DEFAULT NULL,
  `stage` varchar(160) DEFAULT NULL,
  `contestant_a` varchar(160) DEFAULT NULL,
  `contestant_b` varchar(160) DEFAULT NULL,
  `score_a` smallint(5) unsigned DEFAULT NULL,
  `score_b` smallint(5) unsigned DEFAULT NULL,
  `result_note` varchar(200) DEFAULT NULL,
  `venue` varchar(180) DEFAULT NULL,
  `city` varchar(120) DEFAULT NULL,
  `timezone` varchar(64) NOT NULL DEFAULT 'Asia/Yangon',
  `starts_at` datetime NOT NULL,
  `ends_at` datetime DEFAULT NULL,
  `feed_url` varchar(500) DEFAULT NULL,
  `feed_kind` varchar(20) DEFAULT NULL,
  `broadcaster_name` varchar(160) DEFAULT NULL,
  `replay_url` varchar(500) DEFAULT NULL,
  `access` varchar(20) NOT NULL DEFAULT 'free',
  `booking_event_id` bigint(20) unsigned DEFAULT NULL,
  `cover_image_url` varchar(500) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `views_count` bigint(20) unsigned NOT NULL DEFAULT 0,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `live_matches_slug_unique` (`slug`),
  KEY `live_matches_created_by_foreign` (`created_by`),
  KEY `live_matches_air_index` (`status`,`starts_at`),
  KEY `live_matches_sport_index` (`sport`,`status`,`starts_at`),
  KEY `live_matches_feature_index` (`status`,`is_featured`,`starts_at`),
  KEY `live_matches_event_index` (`booking_event_id`),
  CONSTRAINT `live_matches_booking_event_id_foreign` FOREIGN KEY (`booking_event_id`) REFERENCES `booking_events` (`id`) ON DELETE SET NULL,
  CONSTRAINT `live_matches_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `live_view_events`
--

DROP TABLE IF EXISTS `live_view_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `live_view_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `live_match_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `ip_hash` varchar(64) DEFAULT NULL,
  `kind` varchar(10) NOT NULL DEFAULT 'watch',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `live_view_events_user_id_foreign` (`user_id`),
  KEY `live_view_events_watch_index` (`live_match_id`,`created_at`),
  KEY `live_view_events_dedupe_index` (`live_match_id`,`user_id`,`kind`,`created_at`),
  CONSTRAINT `live_view_events_live_match_id_foreign` FOREIGN KEY (`live_match_id`) REFERENCES `live_matches` (`id`) ON DELETE CASCADE,
  CONSTRAINT `live_view_events_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `location_share_updates`
--

DROP TABLE IF EXISTS `location_share_updates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `location_share_updates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `location_share_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `latitude` decimal(10,7) NOT NULL,
  `longitude` decimal(10,7) NOT NULL,
  `accuracy_m` decimal(8,2) DEFAULT NULL,
  `heading` decimal(6,2) DEFAULT NULL,
  `speed_kph` decimal(6,2) DEFAULT NULL,
  `recorded_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `location_share_updates_user_id_foreign` (`user_id`),
  KEY `location_share_updates_location_share_id_id_index` (`location_share_id`,`id`),
  CONSTRAINT `location_share_updates_location_share_id_foreign` FOREIGN KEY (`location_share_id`) REFERENCES `location_shares` (`id`) ON DELETE CASCADE,
  CONSTRAINT `location_share_updates_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `location_shares`
--

DROP TABLE IF EXISTS `location_shares`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `location_shares` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `conversation_id` bigint(20) unsigned DEFAULT NULL,
  `message_id` bigint(20) unsigned DEFAULT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `source_type` varchar(255) DEFAULT NULL,
  `source_id` bigint(20) unsigned DEFAULT NULL,
  `label` varchar(120) DEFAULT NULL,
  `address` varchar(255) DEFAULT NULL,
  `latitude` decimal(10,7) NOT NULL,
  `longitude` decimal(10,7) NOT NULL,
  `accuracy_m` decimal(8,2) DEFAULT NULL,
  `heading` decimal(6,2) DEFAULT NULL,
  `speed_kph` decimal(6,2) DEFAULT NULL,
  `is_live` tinyint(1) NOT NULL DEFAULT 0,
  `audience` varchar(16) NOT NULL DEFAULT 'selected',
  `visible_to` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`visible_to`)),
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `expires_at` timestamp NULL DEFAULT NULL,
  `last_updated_at` timestamp NULL DEFAULT NULL,
  `stopped_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `location_shares_message_id_foreign` (`message_id`),
  KEY `location_shares_source_type_source_id_index` (`source_type`,`source_id`),
  KEY `location_shares_conversation_id_status_index` (`conversation_id`,`status`),
  KEY `location_shares_user_id_status_index` (`user_id`,`status`),
  KEY `location_shares_status_expires_at_index` (`status`,`expires_at`),
  CONSTRAINT `location_shares_conversation_id_foreign` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `location_shares_message_id_foreign` FOREIGN KEY (`message_id`) REFERENCES `messages` (`id`) ON DELETE SET NULL,
  CONSTRAINT `location_shares_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `lost_found_claims`
--

DROP TABLE IF EXISTS `lost_found_claims`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `lost_found_claims` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `post_id` bigint(20) unsigned NOT NULL,
  `claimant_id` bigint(20) unsigned NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `message` text NOT NULL,
  `proof_note` text DEFAULT NULL,
  `contact_phone` varchar(30) DEFAULT NULL,
  `reward_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `reward_currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `reward_escrowed_at` timestamp NULL DEFAULT NULL,
  `reward_escrow_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `reward_released_at` timestamp NULL DEFAULT NULL,
  `payout_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `reward_refunded_at` timestamp NULL DEFAULT NULL,
  `handover_code` varchar(12) DEFAULT NULL,
  `rejection_reason` varchar(255) DEFAULT NULL,
  `dispute_reason` varchar(255) DEFAULT NULL,
  `resolution_note` varchar(255) DEFAULT NULL,
  `accepted_at` timestamp NULL DEFAULT NULL,
  `rejected_at` timestamp NULL DEFAULT NULL,
  `withdrawn_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `disputed_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `lost_found_claims_post_id_claimant_id_unique` (`post_id`,`claimant_id`),
  KEY `lost_found_claims_claimant_id_status_index` (`claimant_id`,`status`),
  KEY `lost_found_claims_status_expires_at_index` (`status`,`expires_at`),
  CONSTRAINT `lost_found_claims_claimant_id_foreign` FOREIGN KEY (`claimant_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `lost_found_claims_post_id_foreign` FOREIGN KEY (`post_id`) REFERENCES `lost_found_posts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `lost_found_posts`
--

DROP TABLE IF EXISTS `lost_found_posts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `lost_found_posts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(32) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `type` varchar(12) NOT NULL,
  `category` varchar(32) NOT NULL DEFAULT 'other',
  `title` varchar(160) NOT NULL,
  `description` text NOT NULL,
  `location_label` varchar(200) NOT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `occurred_at` date DEFAULT NULL,
  `reward_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `reward_currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `reward_escrowed_at` timestamp NULL DEFAULT NULL,
  `reward_escrow_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `reward_released_at` timestamp NULL DEFAULT NULL,
  `reward_refunded_at` timestamp NULL DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'open',
  `accepted_claim_id` bigint(20) unsigned DEFAULT NULL,
  `photo_path` varchar(500) DEFAULT NULL,
  `contact_note` varchar(255) DEFAULT NULL,
  `views_count` int(10) unsigned NOT NULL DEFAULT 0,
  `claims_count` int(10) unsigned NOT NULL DEFAULT 0,
  `resolved_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `lost_found_posts_number_unique` (`number`),
  KEY `lost_found_posts_type_status_category_index` (`type`,`status`,`category`),
  KEY `lost_found_posts_status_expires_at_index` (`status`,`expires_at`),
  KEY `lost_found_posts_user_id_status_index` (`user_id`,`status`),
  KEY `lost_found_posts_latitude_longitude_index` (`latitude`,`longitude`),
  CONSTRAINT `lost_found_posts_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `loyalty_accounts`
--

DROP TABLE IF EXISTS `loyalty_accounts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `loyalty_accounts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `points_balance` bigint(20) NOT NULL DEFAULT 0,
  `lifetime_points` bigint(20) NOT NULL DEFAULT 0,
  `lifetime_spend` bigint(20) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `loyalty_accounts_user_id_unique` (`user_id`),
  CONSTRAINT `loyalty_accounts_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `loyalty_transactions`
--

DROP TABLE IF EXISTS `loyalty_transactions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `loyalty_transactions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `points` bigint(20) NOT NULL,
  `spend_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `reason` varchar(20) NOT NULL,
  `source` varchar(30) DEFAULT NULL,
  `source_id` bigint(20) unsigned DEFAULT NULL,
  `order_id` bigint(20) unsigned DEFAULT NULL,
  `note` varchar(255) DEFAULT NULL,
  `balance_after` bigint(20) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `loyalty_source_unique` (`user_id`,`source`,`source_id`),
  KEY `loyalty_transactions_order_id_foreign` (`order_id`),
  KEY `loyalty_transactions_user_id_id_index` (`user_id`,`id`),
  CONSTRAINT `loyalty_transactions_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL,
  CONSTRAINT `loyalty_transactions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `market_price_alerts`
--

DROP TABLE IF EXISTS `market_price_alerts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `market_price_alerts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `item_id` bigint(20) unsigned NOT NULL,
  `region` varchar(40) NOT NULL DEFAULT 'all',
  `direction` varchar(8) NOT NULL DEFAULT 'any',
  `threshold_percent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `last_notified_at` timestamp NULL DEFAULT NULL,
  `last_notified_quote_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `market_price_alerts_user_id_item_id_region_unique` (`user_id`,`item_id`,`region`),
  KEY `market_price_alerts_last_notified_quote_id_foreign` (`last_notified_quote_id`),
  KEY `market_price_alerts_item_id_region_is_active_index` (`item_id`,`region`,`is_active`),
  CONSTRAINT `market_price_alerts_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `market_price_items` (`id`) ON DELETE CASCADE,
  CONSTRAINT `market_price_alerts_last_notified_quote_id_foreign` FOREIGN KEY (`last_notified_quote_id`) REFERENCES `market_price_quotes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `market_price_alerts_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `market_price_categories`
--

DROP TABLE IF EXISTS `market_price_categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `market_price_categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(40) NOT NULL,
  `name` varchar(80) NOT NULL,
  `name_myanmar` varchar(120) NOT NULL DEFAULT '',
  `icon` varchar(40) NOT NULL DEFAULT 'tag',
  `color` varchar(16) NOT NULL DEFAULT '#b45309',
  `position` int(10) unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `market_price_categories_slug_unique` (`slug`),
  KEY `market_price_categories_is_active_position_index` (`is_active`,`position`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `market_price_items`
--

DROP TABLE IF EXISTS `market_price_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `market_price_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `category_id` bigint(20) unsigned NOT NULL,
  `slug` varchar(80) NOT NULL,
  `name` varchar(120) NOT NULL,
  `name_myanmar` varchar(160) NOT NULL DEFAULT '',
  `unit` varchar(40) NOT NULL,
  `unit_myanmar` varchar(60) NOT NULL DEFAULT '',
  `description` varchar(255) DEFAULT NULL,
  `keywords` varchar(255) DEFAULT NULL,
  `image_url` varchar(500) DEFAULT NULL,
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `position` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `market_price_items_slug_unique` (`slug`),
  KEY `market_price_items_category_id_is_active_index` (`category_id`,`is_active`),
  KEY `market_price_items_is_active_is_featured_index` (`is_active`,`is_featured`),
  CONSTRAINT `market_price_items_category_id_foreign` FOREIGN KEY (`category_id`) REFERENCES `market_price_categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `market_price_quotes`
--

DROP TABLE IF EXISTS `market_price_quotes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `market_price_quotes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `item_id` bigint(20) unsigned NOT NULL,
  `business_id` bigint(20) unsigned DEFAULT NULL,
  `region` varchar(40) NOT NULL,
  `price` bigint(20) unsigned NOT NULL,
  `shop_name` varchar(120) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `source` varchar(16) NOT NULL DEFAULT 'admin',
  `status` varchar(16) NOT NULL DEFAULT 'approved',
  `submitted_by` bigint(20) unsigned DEFAULT NULL,
  `reviewed_by` bigint(20) unsigned DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `rejection_reason` varchar(255) DEFAULT NULL,
  `note` varchar(255) DEFAULT NULL,
  `recorded_on` date NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `market_price_quotes_submitted_by_foreign` (`submitted_by`),
  KEY `market_price_quotes_reviewed_by_foreign` (`reviewed_by`),
  KEY `market_price_quotes_daily_index` (`item_id`,`region`,`recorded_on`,`source`,`shop_name`),
  KEY `market_price_quotes_item_id_region_status_recorded_on_index` (`item_id`,`region`,`status`,`recorded_on`),
  KEY `market_price_quotes_status_created_at_index` (`status`,`created_at`),
  KEY `market_price_quotes_latitude_longitude_index` (`latitude`,`longitude`),
  KEY `market_price_quotes_business_id_index` (`business_id`),
  CONSTRAINT `market_price_quotes_business_id_foreign` FOREIGN KEY (`business_id`) REFERENCES `businesses` (`id`) ON DELETE SET NULL,
  CONSTRAINT `market_price_quotes_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `market_price_items` (`id`) ON DELETE CASCADE,
  CONSTRAINT `market_price_quotes_reviewed_by_foreign` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `market_price_quotes_submitted_by_foreign` FOREIGN KEY (`submitted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `marketplace_favorites`
--

DROP TABLE IF EXISTS `marketplace_favorites`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `marketplace_favorites` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `marketplace_listing_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `marketplace_favorites_marketplace_listing_id_user_id_unique` (`marketplace_listing_id`,`user_id`),
  KEY `marketplace_favorites_user_id_created_at_index` (`user_id`,`created_at`),
  CONSTRAINT `marketplace_favorites_marketplace_listing_id_foreign` FOREIGN KEY (`marketplace_listing_id`) REFERENCES `marketplace_listings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `marketplace_favorites_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `marketplace_listing_images`
--

DROP TABLE IF EXISTS `marketplace_listing_images`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `marketplace_listing_images` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `marketplace_listing_id` bigint(20) unsigned NOT NULL,
  `path` varchar(500) NOT NULL,
  `position` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `marketplace_listing_images_marketplace_listing_id_position_index` (`marketplace_listing_id`,`position`),
  CONSTRAINT `marketplace_listing_images_marketplace_listing_id_foreign` FOREIGN KEY (`marketplace_listing_id`) REFERENCES `marketplace_listings` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `marketplace_listings`
--

DROP TABLE IF EXISTS `marketplace_listings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `marketplace_listings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `title` varchar(180) NOT NULL,
  `slug` varchar(220) NOT NULL,
  `description` text DEFAULT NULL,
  `listing_type` varchar(20) NOT NULL DEFAULT 'sell',
  `sale_mode` varchar(16) NOT NULL DEFAULT 'public',
  `category` varchar(40) NOT NULL DEFAULT 'other',
  `condition` varchar(20) DEFAULT NULL,
  `price_type` varchar(20) NOT NULL DEFAULT 'negotiable',
  `price` bigint(20) unsigned DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `brand` varchar(80) DEFAULT NULL,
  `model` varchar(80) DEFAULT NULL,
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `location` varchar(120) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `contact_phone` varchar(40) DEFAULT NULL,
  `contact_email` varchar(160) DEFAULT NULL,
  `delivery_options` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`delivery_options`)),
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `views_count` int(10) unsigned NOT NULL DEFAULT 0,
  `favorites_count` int(10) unsigned NOT NULL DEFAULT 0,
  `offers_count` int(10) unsigned NOT NULL DEFAULT 0,
  `expires_at` timestamp NULL DEFAULT NULL,
  `sold_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `marketplace_listings_slug_unique` (`slug`),
  KEY `marketplace_listings_status_category_index` (`status`,`category`),
  KEY `marketplace_listings_status_listing_type_index` (`status`,`listing_type`),
  KEY `marketplace_listings_status_condition_index` (`status`,`condition`),
  KEY `marketplace_listings_status_is_featured_index` (`status`,`is_featured`),
  KEY `marketplace_listings_user_id_status_index` (`user_id`,`status`),
  KEY `marketplace_listings_status_price_index` (`status`,`price`),
  KEY `marketplace_listings_status_expires_at_index` (`status`,`expires_at`),
  KEY `marketplace_listings_sale_mode_status_index` (`sale_mode`,`status`),
  CONSTRAINT `marketplace_listings_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `marketplace_offers`
--

DROP TABLE IF EXISTS `marketplace_offers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `marketplace_offers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `marketplace_listing_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `amount` bigint(20) unsigned NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `message` varchar(500) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `marketplace_offers_marketplace_listing_id_status_index` (`marketplace_listing_id`,`status`),
  KEY `marketplace_offers_user_id_created_at_index` (`user_id`,`created_at`),
  CONSTRAINT `marketplace_offers_marketplace_listing_id_foreign` FOREIGN KEY (`marketplace_listing_id`) REFERENCES `marketplace_listings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `marketplace_offers_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `media_scans`
--

DROP TABLE IF EXISTS `media_scans`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `media_scans` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `disk` varchar(40) NOT NULL,
  `path` varchar(500) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `signature` varchar(255) DEFAULT NULL,
  `scanner` varchar(40) DEFAULT NULL,
  `size` bigint(20) unsigned DEFAULT NULL,
  `scanned_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `media_scans_status_index` (`status`),
  KEY `media_scans_disk_index` (`disk`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `membership_plans`
--

DROP TABLE IF EXISTS `membership_plans`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `membership_plans` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `slug` varchar(140) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `price` bigint(20) NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `duration_days` int(10) unsigned NOT NULL DEFAULT 30,
  `trial_days` int(10) unsigned NOT NULL DEFAULT 0,
  `discount_percent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `min_spend_for_discount` bigint(20) NOT NULL DEFAULT 0,
  `max_discount_amount` bigint(20) DEFAULT NULL,
  `tier_level` int(10) unsigned NOT NULL DEFAULT 0,
  `yearly_discount_percent` tinyint(3) unsigned NOT NULL DEFAULT 17,
  `free_shipping` tinyint(1) NOT NULL DEFAULT 0,
  `points_multiplier` decimal(4,2) NOT NULL DEFAULT 1.00,
  `perks` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`perks`)),
  `position` int(11) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `membership_plans_slug_unique` (`slug`),
  KEY `membership_plans_is_active_position_index` (`is_active`,`position`),
  KEY `membership_plans_featured_idx` (`is_featured`,`is_active`,`position`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `membership_subscriptions`
--

DROP TABLE IF EXISTS `membership_subscriptions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `membership_subscriptions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `membership_plan_id` bigint(20) unsigned NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `billing_cycle` varchar(10) NOT NULL DEFAULT 'monthly',
  `period_days` int(10) unsigned DEFAULT NULL,
  `price_paid` bigint(20) NOT NULL DEFAULT 0,
  `base_price` bigint(20) NOT NULL DEFAULT 0,
  `discount_amount` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `payment_id` bigint(20) unsigned DEFAULT NULL,
  `starts_at` timestamp NULL DEFAULT NULL,
  `ends_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `auto_renew` tinyint(1) NOT NULL DEFAULT 0,
  `renewal_count` int(10) unsigned NOT NULL DEFAULT 0,
  `renewal_failures` int(10) unsigned NOT NULL DEFAULT 0,
  `expiry_reminder_stage` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `proration_credit` bigint(20) NOT NULL DEFAULT 0,
  `is_trial` tinyint(1) NOT NULL DEFAULT 0,
  `trial_ends_at` timestamp NULL DEFAULT NULL,
  `grace_ends_at` timestamp NULL DEFAULT NULL,
  `is_comped` tinyint(1) NOT NULL DEFAULT 0,
  `renewed_at` timestamp NULL DEFAULT NULL,
  `refunded_at` timestamp NULL DEFAULT NULL,
  `switched_from_plan_id` bigint(20) unsigned DEFAULT NULL,
  `granted_by_id` bigint(20) unsigned DEFAULT NULL,
  `refunded_by_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `membership_subscriptions_membership_plan_id_foreign` (`membership_plan_id`),
  KEY `membership_subscriptions_payment_id_foreign` (`payment_id`),
  KEY `membership_subscriptions_user_id_status_index` (`user_id`,`status`),
  KEY `membership_subscriptions_status_ends_at_index` (`status`,`ends_at`),
  KEY `membership_subscriptions_billing_cycle_status_index` (`billing_cycle`,`status`),
  KEY `membership_subscriptions_switched_from_plan_id_foreign` (`switched_from_plan_id`),
  KEY `membership_subscriptions_granted_by_id_foreign` (`granted_by_id`),
  KEY `membership_subscriptions_refunded_by_id_foreign` (`refunded_by_id`),
  KEY `membership_subs_renewal_due_idx` (`auto_renew`,`status`,`ends_at`),
  CONSTRAINT `membership_subscriptions_granted_by_id_foreign` FOREIGN KEY (`granted_by_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `membership_subscriptions_membership_plan_id_foreign` FOREIGN KEY (`membership_plan_id`) REFERENCES `membership_plans` (`id`) ON DELETE CASCADE,
  CONSTRAINT `membership_subscriptions_payment_id_foreign` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `membership_subscriptions_refunded_by_id_foreign` FOREIGN KEY (`refunded_by_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `membership_subscriptions_switched_from_plan_id_foreign` FOREIGN KEY (`switched_from_plan_id`) REFERENCES `membership_plans` (`id`) ON DELETE SET NULL,
  CONSTRAINT `membership_subscriptions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `message_reactions`
--

DROP TABLE IF EXISTS `message_reactions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `message_reactions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `message_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `emoji` varchar(16) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `message_reactions_message_id_user_id_unique` (`message_id`,`user_id`),
  KEY `message_reactions_user_id_index` (`user_id`),
  CONSTRAINT `message_reactions_message_id_foreign` FOREIGN KEY (`message_id`) REFERENCES `messages` (`id`) ON DELETE CASCADE,
  CONSTRAINT `message_reactions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `message_templates`
--

DROP TABLE IF EXISTS `message_templates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `message_templates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned DEFAULT NULL,
  `kind` varchar(20) NOT NULL DEFAULT 'in_app',
  `key` varchar(80) NOT NULL,
  `name` varchar(120) NOT NULL,
  `subject` varchar(200) DEFAULT NULL,
  `body` text NOT NULL,
  `placeholders` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`placeholders`)),
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `message_templates_lookup_index` (`workspace_id`,`kind`,`key`),
  CONSTRAINT `message_templates_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `messages`
--

DROP TABLE IF EXISTS `messages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `messages` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `conversation_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `reply_to_id` bigint(20) unsigned DEFAULT NULL,
  `body` text NOT NULL,
  `type` varchar(16) NOT NULL DEFAULT 'text',
  `edited_at` timestamp NULL DEFAULT NULL,
  `attachment_path` varchar(2048) DEFAULT NULL,
  `attachment_name` varchar(255) DEFAULT NULL,
  `attachment_mime` varchar(128) DEFAULT NULL,
  `attachment_size` bigint(20) unsigned DEFAULT NULL,
  `attachment_duration` int(10) unsigned DEFAULT NULL,
  `attachment_width` int(10) unsigned DEFAULT NULL,
  `attachment_height` int(10) unsigned DEFAULT NULL,
  `client_id` char(36) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `reference_type` varchar(255) DEFAULT NULL,
  `reference_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `messages_conversation_id_user_id_client_id_unique` (`conversation_id`,`user_id`,`client_id`),
  KEY `messages_user_id_foreign` (`user_id`),
  KEY `messages_conversation_id_id_index` (`conversation_id`,`id`),
  KEY `messages_reply_to_id_foreign` (`reply_to_id`),
  KEY `messages_conversation_id_type_index` (`conversation_id`,`type`),
  KEY `messages_reference_type_reference_id_index` (`reference_type`,`reference_id`),
  CONSTRAINT `messages_conversation_id_foreign` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `messages_reply_to_id_foreign` FOREIGN KEY (`reply_to_id`) REFERENCES `messages` (`id`) ON DELETE SET NULL,
  CONSTRAINT `messages_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `migrations`
--

DROP TABLE IF EXISTS `migrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `migrations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(255) NOT NULL,
  `batch` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=237 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mindfulness_ai_conversations`
--

DROP TABLE IF EXISTS `mindfulness_ai_conversations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mindfulness_ai_conversations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `title` varchar(150) DEFAULT NULL,
  `last_message_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `mindfulness_ai_conversations_user_id_last_message_at_index` (`user_id`,`last_message_at`),
  CONSTRAINT `mindfulness_ai_conversations_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mindfulness_ai_messages`
--

DROP TABLE IF EXISTS `mindfulness_ai_messages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mindfulness_ai_messages` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `conversation_id` bigint(20) unsigned NOT NULL,
  `role` varchar(12) NOT NULL,
  `content` text NOT NULL,
  `language` varchar(8) NOT NULL DEFAULT 'my',
  `citations` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`citations`)),
  `is_saved` tinyint(1) NOT NULL DEFAULT 0,
  `feedback` varchar(12) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `mindfulness_ai_messages_conversation_id_created_at_index` (`conversation_id`,`created_at`),
  KEY `mindfulness_ai_messages_is_saved_created_at_index` (`is_saved`,`created_at`),
  CONSTRAINT `mindfulness_ai_messages_conversation_id_foreign` FOREIGN KEY (`conversation_id`) REFERENCES `mindfulness_ai_conversations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mindfulness_item_comments`
--

DROP TABLE IF EXISTS `mindfulness_item_comments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mindfulness_item_comments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `item_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `body` text NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `mindfulness_item_comments_item_id_created_at_index` (`item_id`,`created_at`),
  KEY `mindfulness_item_comments_user_id_created_at_index` (`user_id`,`created_at`),
  CONSTRAINT `mindfulness_item_comments_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `mindfulness_items` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mindfulness_item_comments_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mindfulness_item_likes`
--

DROP TABLE IF EXISTS `mindfulness_item_likes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mindfulness_item_likes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `item_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mindfulness_item_likes_item_id_user_id_unique` (`item_id`,`user_id`),
  KEY `mindfulness_item_likes_user_id_item_id_index` (`user_id`,`item_id`),
  CONSTRAINT `mindfulness_item_likes_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `mindfulness_items` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mindfulness_item_likes_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mindfulness_items`
--

DROP TABLE IF EXISTS `mindfulness_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mindfulness_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `type` varchar(16) NOT NULL,
  `origin` varchar(12) NOT NULL DEFAULT 'admin',
  `slug` varchar(120) NOT NULL,
  `title` varchar(180) NOT NULL,
  `title_myanmar` varchar(220) DEFAULT NULL,
  `teacher` varchar(120) DEFAULT NULL,
  `narrator` varchar(120) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `source_url` varchar(600) DEFAULT NULL,
  `excerpt` varchar(280) DEFAULT NULL,
  `topic` varchar(60) NOT NULL DEFAULT 'general',
  `language` varchar(8) NOT NULL DEFAULT 'my',
  `cover_path` varchar(255) DEFAULT NULL,
  `media_path` varchar(255) DEFAULT NULL,
  `media_mime` varchar(100) DEFAULT NULL,
  `media_size` bigint(20) unsigned NOT NULL DEFAULT 0,
  `duration_seconds` int(10) unsigned NOT NULL DEFAULT 0,
  `page_count` int(10) unsigned NOT NULL DEFAULT 0,
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `is_published` tinyint(1) NOT NULL DEFAULT 0,
  `status` varchar(16) NOT NULL DEFAULT 'approved',
  `reviewed_by` bigint(20) unsigned DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `review_note` varchar(255) DEFAULT NULL,
  `published_at` timestamp NULL DEFAULT NULL,
  `position` int(10) unsigned NOT NULL DEFAULT 0,
  `play_count` int(10) unsigned NOT NULL DEFAULT 0,
  `likes_count` int(10) unsigned NOT NULL DEFAULT 0,
  `comment_count` int(10) unsigned NOT NULL DEFAULT 0,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mindfulness_items_slug_unique` (`slug`),
  KEY `mindfulness_items_created_by_foreign` (`created_by`),
  KEY `mindfulness_items_type_is_published_position_index` (`type`,`is_published`,`position`),
  KEY `mindfulness_items_is_published_is_featured_index` (`is_published`,`is_featured`),
  KEY `mindfulness_items_topic_is_published_index` (`topic`,`is_published`),
  KEY `mindfulness_items_reviewed_by_foreign` (`reviewed_by`),
  KEY `mindfulness_items_review_index` (`status`,`created_by`),
  CONSTRAINT `mindfulness_items_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `mindfulness_items_reviewed_by_foreign` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mindfulness_meditation_sessions`
--

DROP TABLE IF EXISTS `mindfulness_meditation_sessions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mindfulness_meditation_sessions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `client_uuid` char(36) NOT NULL,
  `meditation_type` varchar(32) NOT NULL,
  `item_id` bigint(20) unsigned DEFAULT NULL,
  `duration_seconds` int(10) unsigned NOT NULL DEFAULT 0,
  `is_completed` tinyint(1) NOT NULL DEFAULT 0,
  `mood_note` varchar(255) DEFAULT NULL,
  `started_at` timestamp NOT NULL,
  `ended_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mindfulness_meditation_sessions_user_id_client_uuid_unique` (`user_id`,`client_uuid`),
  KEY `mindfulness_meditation_sessions_item_id_foreign` (`item_id`),
  KEY `mindfulness_meditation_sessions_user_id_started_at_index` (`user_id`,`started_at`),
  KEY `mindfulness_meditation_sessions_user_id_meditation_type_index` (`user_id`,`meditation_type`),
  CONSTRAINT `mindfulness_meditation_sessions_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `mindfulness_items` (`id`) ON DELETE SET NULL,
  CONSTRAINT `mindfulness_meditation_sessions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mindfulness_monk_questions`
--

DROP TABLE IF EXISTS `mindfulness_monk_questions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mindfulness_monk_questions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `question` text NOT NULL,
  `answer` text DEFAULT NULL,
  `answered_by` bigint(20) unsigned DEFAULT NULL,
  `answered_at` timestamp NULL DEFAULT NULL,
  `status` varchar(12) NOT NULL DEFAULT 'pending',
  `is_public` tinyint(1) NOT NULL DEFAULT 0,
  `category` varchar(60) NOT NULL DEFAULT 'general',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `mindfulness_monk_questions_answered_by_foreign` (`answered_by`),
  KEY `mindfulness_monk_questions_status_is_public_index` (`status`,`is_public`),
  KEY `mindfulness_monk_questions_user_id_created_at_index` (`user_id`,`created_at`),
  CONSTRAINT `mindfulness_monk_questions_answered_by_foreign` FOREIGN KEY (`answered_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `mindfulness_monk_questions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mindfulness_paded_sessions`
--

DROP TABLE IF EXISTS `mindfulness_paded_sessions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mindfulness_paded_sessions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `client_uuid` char(36) NOT NULL,
  `beads_per_round` smallint(5) unsigned NOT NULL DEFAULT 108,
  `target_rounds` smallint(5) unsigned NOT NULL DEFAULT 1,
  `completed_rounds` smallint(5) unsigned NOT NULL DEFAULT 0,
  `bead_count` int(10) unsigned NOT NULL DEFAULT 0,
  `duration_seconds` int(10) unsigned NOT NULL DEFAULT 0,
  `is_completed` tinyint(1) NOT NULL DEFAULT 0,
  `note` varchar(255) DEFAULT NULL,
  `started_at` timestamp NOT NULL,
  `ended_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mindfulness_paded_sessions_user_id_client_uuid_unique` (`user_id`,`client_uuid`),
  KEY `mindfulness_paded_sessions_user_id_started_at_index` (`user_id`,`started_at`),
  KEY `mindfulness_paded_sessions_user_id_is_completed_index` (`user_id`,`is_completed`),
  CONSTRAINT `mindfulness_paded_sessions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_cards`
--

DROP TABLE IF EXISTS `mingalarpar_cards`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_cards` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `offer_id` bigint(20) unsigned NOT NULL,
  `tier_id` bigint(20) unsigned NOT NULL,
  `card_number` varchar(32) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `price_paid` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'ATT',
  `payment_id` bigint(20) unsigned DEFAULT NULL,
  `granted_by` bigint(20) unsigned DEFAULT NULL,
  `starts_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `last_redeemed_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `cancel_reason` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mingalarpar_cards_card_number_unique` (`card_number`),
  KEY `mingalarpar_cards_tier_id_foreign` (`tier_id`),
  KEY `mingalarpar_cards_payment_id_foreign` (`payment_id`),
  KEY `mingalarpar_cards_granted_by_foreign` (`granted_by`),
  KEY `mingalarpar_cards_user_id_status_index` (`user_id`,`status`),
  KEY `mingalarpar_cards_status_expires_at_index` (`status`,`expires_at`),
  KEY `mingalarpar_cards_offer_id_index` (`offer_id`),
  CONSTRAINT `mingalarpar_cards_granted_by_foreign` FOREIGN KEY (`granted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `mingalarpar_cards_offer_id_foreign` FOREIGN KEY (`offer_id`) REFERENCES `mingalarpar_offers` (`id`),
  CONSTRAINT `mingalarpar_cards_payment_id_foreign` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `mingalarpar_cards_tier_id_foreign` FOREIGN KEY (`tier_id`) REFERENCES `mingalarpar_tiers` (`id`),
  CONSTRAINT `mingalarpar_cards_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_market_categories`
--

DROP TABLE IF EXISTS `mingalarpar_market_categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_market_categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `parent_id` bigint(20) unsigned DEFAULT NULL,
  `slug` varchar(140) NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `icon` varchar(80) DEFAULT NULL,
  `image_url` varchar(500) DEFAULT NULL,
  `position` int(11) NOT NULL DEFAULT 0,
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mingalarpar_market_categories_slug_unique` (`slug`),
  KEY `mp_market_categories_active_idx` (`is_active`,`position`),
  KEY `mp_market_categories_parent_idx` (`parent_id`,`position`),
  CONSTRAINT `mingalarpar_market_categories_parent_id_foreign` FOREIGN KEY (`parent_id`) REFERENCES `mingalarpar_market_categories` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_market_coupons`
--

DROP TABLE IF EXISTS `mingalarpar_market_coupons`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_market_coupons` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `redemption_id` bigint(20) unsigned NOT NULL,
  `offer_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `code` varchar(20) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `expires_at` timestamp NOT NULL,
  `used_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mingalarpar_market_coupons_redemption_id_unique` (`redemption_id`),
  UNIQUE KEY `mingalarpar_market_coupons_code_unique` (`code`),
  KEY `mingalarpar_market_coupons_offer_id_foreign` (`offer_id`),
  KEY `mp_market_coupons_expiry_idx` (`status`,`expires_at`),
  KEY `mp_market_coupons_user_idx` (`user_id`,`status`),
  CONSTRAINT `mingalarpar_market_coupons_offer_id_foreign` FOREIGN KEY (`offer_id`) REFERENCES `mingalarpar_market_offers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mingalarpar_market_coupons_redemption_id_foreign` FOREIGN KEY (`redemption_id`) REFERENCES `mingalarpar_market_redemptions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mingalarpar_market_coupons_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_market_favorites`
--

DROP TABLE IF EXISTS `mingalarpar_market_favorites`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_market_favorites` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `offer_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mp_market_favorites_unique` (`user_id`,`offer_id`),
  KEY `mp_market_favorites_offer_idx` (`offer_id`),
  CONSTRAINT `mingalarpar_market_favorites_offer_id_foreign` FOREIGN KEY (`offer_id`) REFERENCES `mingalarpar_market_offers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mingalarpar_market_favorites_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_market_hours`
--

DROP TABLE IF EXISTS `mingalarpar_market_hours`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_market_hours` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `location_id` bigint(20) unsigned NOT NULL,
  `day_of_week` tinyint(3) unsigned NOT NULL,
  `opens_at` time DEFAULT NULL,
  `closes_at` time DEFAULT NULL,
  `is_closed` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mp_market_hours_location_day_uq` (`location_id`,`day_of_week`),
  CONSTRAINT `mingalarpar_market_hours_location_id_foreign` FOREIGN KEY (`location_id`) REFERENCES `mingalarpar_market_locations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_market_locations`
--

DROP TABLE IF EXISTS `mingalarpar_market_locations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_market_locations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `merchant_id` bigint(20) unsigned NOT NULL,
  `name` varchar(120) NOT NULL,
  `address` varchar(255) DEFAULT NULL,
  `city` varchar(100) DEFAULT NULL,
  `township` varchar(100) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `is_primary` tinyint(1) NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `mp_market_locations_merchant_idx` (`merchant_id`,`status`),
  KEY `mp_market_locations_coords_idx` (`latitude`,`longitude`),
  CONSTRAINT `mingalarpar_market_locations_merchant_id_foreign` FOREIGN KEY (`merchant_id`) REFERENCES `mingalarpar_market_merchants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_market_merchant_users`
--

DROP TABLE IF EXISTS `mingalarpar_market_merchant_users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_market_merchant_users` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `merchant_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `role` varchar(20) NOT NULL DEFAULT 'staff',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mp_market_merchant_users_unique` (`merchant_id`,`user_id`),
  KEY `mp_market_merchant_users_user_idx` (`user_id`),
  CONSTRAINT `mingalarpar_market_merchant_users_merchant_id_foreign` FOREIGN KEY (`merchant_id`) REFERENCES `mingalarpar_market_merchants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mingalarpar_market_merchant_users_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_market_merchants`
--

DROP TABLE IF EXISTS `mingalarpar_market_merchants`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_market_merchants` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `public_id` varchar(26) NOT NULL,
  `business_id` bigint(20) unsigned DEFAULT NULL,
  `owner_user_id` bigint(20) unsigned NOT NULL,
  `name` varchar(160) NOT NULL,
  `slug` varchar(180) NOT NULL,
  `description` text DEFAULT NULL,
  `logo_url` varchar(500) DEFAULT NULL,
  `cover_url` varchar(500) DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `email` varchar(190) DEFAULT NULL,
  `website` varchar(255) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `verification_status` varchar(20) NOT NULL DEFAULT 'unverified',
  `review_note` varchar(255) DEFAULT NULL,
  `approved_at` timestamp NULL DEFAULT NULL,
  `approved_by` bigint(20) unsigned DEFAULT NULL,
  `suspended_at` timestamp NULL DEFAULT NULL,
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mingalarpar_market_merchants_public_id_unique` (`public_id`),
  UNIQUE KEY `mingalarpar_market_merchants_slug_unique` (`slug`),
  UNIQUE KEY `mingalarpar_market_merchants_business_id_unique` (`business_id`),
  KEY `mingalarpar_market_merchants_approved_by_foreign` (`approved_by`),
  KEY `mp_market_merchants_status_idx` (`status`,`is_featured`),
  KEY `mp_market_merchants_owner_idx` (`owner_user_id`),
  CONSTRAINT `mingalarpar_market_merchants_approved_by_foreign` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `mingalarpar_market_merchants_business_id_foreign` FOREIGN KEY (`business_id`) REFERENCES `businesses` (`id`) ON DELETE SET NULL,
  CONSTRAINT `mingalarpar_market_merchants_owner_user_id_foreign` FOREIGN KEY (`owner_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_market_offer_locations`
--

DROP TABLE IF EXISTS `mingalarpar_market_offer_locations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_market_offer_locations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `offer_id` bigint(20) unsigned NOT NULL,
  `location_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mp_market_offer_locations_unique` (`offer_id`,`location_id`),
  KEY `mingalarpar_market_offer_locations_location_id_foreign` (`location_id`),
  CONSTRAINT `mingalarpar_market_offer_locations_location_id_foreign` FOREIGN KEY (`location_id`) REFERENCES `mingalarpar_market_locations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mingalarpar_market_offer_locations_offer_id_foreign` FOREIGN KEY (`offer_id`) REFERENCES `mingalarpar_market_offers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_market_offer_media`
--

DROP TABLE IF EXISTS `mingalarpar_market_offer_media`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_market_offer_media` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `offer_id` bigint(20) unsigned NOT NULL,
  `url` varchar(500) NOT NULL,
  `type` varchar(20) NOT NULL DEFAULT 'image',
  `alt` varchar(160) DEFAULT NULL,
  `position` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `mp_market_offer_media_offer_idx` (`offer_id`,`position`),
  CONSTRAINT `mingalarpar_market_offer_media_offer_id_foreign` FOREIGN KEY (`offer_id`) REFERENCES `mingalarpar_market_offers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_market_offer_views`
--

DROP TABLE IF EXISTS `mingalarpar_market_offer_views`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_market_offer_views` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `offer_id` bigint(20) unsigned NOT NULL,
  `viewed_at` datetime NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mp_market_offer_views_unique` (`user_id`,`offer_id`),
  KEY `mp_market_offer_views_user_idx` (`user_id`,`viewed_at`),
  KEY `mp_market_offer_views_offer_idx` (`offer_id`),
  CONSTRAINT `mingalarpar_market_offer_views_offer_id_foreign` FOREIGN KEY (`offer_id`) REFERENCES `mingalarpar_market_offers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mingalarpar_market_offer_views_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_market_offers`
--

DROP TABLE IF EXISTS `mingalarpar_market_offers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_market_offers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `merchant_id` bigint(20) unsigned NOT NULL,
  `category_id` bigint(20) unsigned DEFAULT NULL,
  `title` varchar(160) NOT NULL,
  `slug` varchar(190) NOT NULL,
  `description` text DEFAULT NULL,
  `terms` text DEFAULT NULL,
  `discount_type` varchar(20) NOT NULL DEFAULT 'percent',
  `discount_value` bigint(20) unsigned NOT NULL DEFAULT 0,
  `original_price` bigint(20) DEFAULT NULL,
  `discounted_price` bigint(20) DEFAULT NULL,
  `max_discount` bigint(20) DEFAULT NULL,
  `min_spend` bigint(20) NOT NULL DEFAULT 0,
  `redemption_method` varchar(20) NOT NULL DEFAULT 'qr',
  `max_redemptions` int(10) unsigned DEFAULT NULL,
  `per_member_limit` int(10) unsigned NOT NULL DEFAULT 1,
  `requires_membership` tinyint(1) NOT NULL DEFAULT 1,
  `min_tier_rank` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `starts_at` timestamp NULL DEFAULT NULL,
  `ends_at` timestamp NULL DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `review_note` varchar(255) DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `reviewed_by` bigint(20) unsigned DEFAULT NULL,
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `cover_url` varchar(500) DEFAULT NULL,
  `view_count` int(10) unsigned NOT NULL DEFAULT 0,
  `redemption_count` int(10) unsigned NOT NULL DEFAULT 0,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `published_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mingalarpar_market_offers_slug_unique` (`slug`),
  KEY `mingalarpar_market_offers_reviewed_by_foreign` (`reviewed_by`),
  KEY `mingalarpar_market_offers_created_by_foreign` (`created_by`),
  KEY `mp_market_offers_window_idx` (`status`,`starts_at`,`ends_at`),
  KEY `mp_market_offers_merchant_idx` (`merchant_id`,`status`),
  KEY `mp_market_offers_category_idx` (`category_id`,`status`),
  KEY `mp_market_offers_featured_idx` (`is_featured`,`status`),
  KEY `mp_market_offers_discount_idx` (`discount_type`),
  CONSTRAINT `mingalarpar_market_offers_category_id_foreign` FOREIGN KEY (`category_id`) REFERENCES `mingalarpar_market_categories` (`id`) ON DELETE SET NULL,
  CONSTRAINT `mingalarpar_market_offers_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `mingalarpar_market_offers_merchant_id_foreign` FOREIGN KEY (`merchant_id`) REFERENCES `mingalarpar_market_merchants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mingalarpar_market_offers_reviewed_by_foreign` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_market_redemption_events`
--

DROP TABLE IF EXISTS `mingalarpar_market_redemption_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_market_redemption_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `redemption_id` bigint(20) unsigned NOT NULL,
  `event` varchar(30) NOT NULL,
  `actor_user_id` bigint(20) unsigned DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `mingalarpar_market_redemption_events_actor_user_id_foreign` (`actor_user_id`),
  KEY `mp_market_redemption_events_idx` (`redemption_id`,`id`),
  KEY `mp_market_redemption_events_event_idx` (`event`),
  CONSTRAINT `mingalarpar_market_redemption_events_actor_user_id_foreign` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `mingalarpar_market_redemption_events_redemption_id_foreign` FOREIGN KEY (`redemption_id`) REFERENCES `mingalarpar_market_redemptions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_market_redemptions`
--

DROP TABLE IF EXISTS `mingalarpar_market_redemptions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_market_redemptions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `reference` char(26) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `merchant_id` bigint(20) unsigned NOT NULL,
  `offer_id` bigint(20) unsigned NOT NULL,
  `location_id` bigint(20) unsigned DEFAULT NULL,
  `tier_key` varchar(20) NOT NULL,
  `tier_name` varchar(60) NOT NULL,
  `sequence` int(10) unsigned NOT NULL DEFAULT 1,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `bill_amount` bigint(20) DEFAULT NULL,
  `bill_proof_path` varchar(255) DEFAULT NULL,
  `bill_submitted_at` timestamp NULL DEFAULT NULL,
  `bill_reviewed_at` timestamp NULL DEFAULT NULL,
  `bill_reviewed_by` bigint(20) unsigned DEFAULT NULL,
  `bill_review_note` varchar(255) DEFAULT NULL,
  `discount_amount` bigint(20) NOT NULL DEFAULT 0,
  `final_amount` bigint(20) DEFAULT NULL,
  `currency` char(3) NOT NULL DEFAULT 'ATT',
  `token_hash` char(64) NOT NULL,
  `expires_at` timestamp NOT NULL,
  `validated_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `validated_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `voided_at` timestamp NULL DEFAULT NULL,
  `void_reason` varchar(255) DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mp_market_redemptions_user_offer_seq_uq` (`user_id`,`offer_id`,`sequence`),
  UNIQUE KEY `mingalarpar_market_redemptions_reference_unique` (`reference`),
  UNIQUE KEY `mingalarpar_market_redemptions_token_hash_unique` (`token_hash`),
  KEY `mingalarpar_market_redemptions_offer_id_foreign` (`offer_id`),
  KEY `mingalarpar_market_redemptions_location_id_foreign` (`location_id`),
  KEY `mingalarpar_market_redemptions_validated_by_user_id_foreign` (`validated_by_user_id`),
  KEY `mp_market_redemptions_expiry_idx` (`status`,`expires_at`),
  KEY `mp_market_redemptions_merchant_idx` (`merchant_id`,`status`),
  KEY `mp_market_redemptions_user_idx` (`user_id`,`status`),
  KEY `mingalarpar_market_redemptions_bill_reviewed_by_foreign` (`bill_reviewed_by`),
  CONSTRAINT `mingalarpar_market_redemptions_bill_reviewed_by_foreign` FOREIGN KEY (`bill_reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `mingalarpar_market_redemptions_location_id_foreign` FOREIGN KEY (`location_id`) REFERENCES `mingalarpar_market_locations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `mingalarpar_market_redemptions_merchant_id_foreign` FOREIGN KEY (`merchant_id`) REFERENCES `mingalarpar_market_merchants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mingalarpar_market_redemptions_offer_id_foreign` FOREIGN KEY (`offer_id`) REFERENCES `mingalarpar_market_offers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mingalarpar_market_redemptions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mingalarpar_market_redemptions_validated_by_user_id_foreign` FOREIGN KEY (`validated_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_market_savings`
--

DROP TABLE IF EXISTS `mingalarpar_market_savings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_market_savings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `lifetime_saved` bigint(20) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mingalarpar_market_savings_user_id_unique` (`user_id`),
  CONSTRAINT `mingalarpar_market_savings_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_market_savings_transactions`
--

DROP TABLE IF EXISTS `mingalarpar_market_savings_transactions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_market_savings_transactions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `redemption_id` bigint(20) unsigned NOT NULL,
  `merchant_id` bigint(20) unsigned NOT NULL,
  `offer_id` bigint(20) unsigned NOT NULL,
  `amount` bigint(20) NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'ATT',
  `occurred_at` timestamp NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mingalarpar_market_savings_transactions_redemption_id_unique` (`redemption_id`),
  KEY `mingalarpar_market_savings_transactions_offer_id_foreign` (`offer_id`),
  KEY `mp_market_savings_user_idx` (`user_id`,`occurred_at`),
  KEY `mp_market_savings_merchant_idx` (`merchant_id`,`occurred_at`),
  CONSTRAINT `mingalarpar_market_savings_transactions_merchant_id_foreign` FOREIGN KEY (`merchant_id`) REFERENCES `mingalarpar_market_merchants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mingalarpar_market_savings_transactions_offer_id_foreign` FOREIGN KEY (`offer_id`) REFERENCES `mingalarpar_market_offers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mingalarpar_market_savings_transactions_redemption_id_foreign` FOREIGN KEY (`redemption_id`) REFERENCES `mingalarpar_market_redemptions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mingalarpar_market_savings_transactions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_offers`
--

DROP TABLE IF EXISTS `mingalarpar_offers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_offers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `tier_id` bigint(20) unsigned NOT NULL,
  `name` varchar(120) NOT NULL,
  `slug` varchar(140) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `kind` varchar(20) NOT NULL DEFAULT 'standard',
  `price` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `duration_days` int(10) unsigned NOT NULL DEFAULT 365,
  `bonus_discount_percent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `starts_at` timestamp NULL DEFAULT NULL,
  `ends_at` timestamp NULL DEFAULT NULL,
  `quota` int(10) unsigned DEFAULT NULL,
  `per_user_limit` int(10) unsigned NOT NULL DEFAULT 1,
  `image_url` varchar(500) DEFAULT NULL,
  `terms` text DEFAULT NULL,
  `position` int(11) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mingalarpar_offers_slug_unique` (`slug`),
  KEY `mingalarpar_offers_tier_id_foreign` (`tier_id`),
  KEY `mingalarpar_offers_is_active_kind_position_index` (`is_active`,`kind`,`position`),
  KEY `mingalarpar_offers_starts_at_ends_at_index` (`starts_at`,`ends_at`),
  CONSTRAINT `mingalarpar_offers_tier_id_foreign` FOREIGN KEY (`tier_id`) REFERENCES `mingalarpar_tiers` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_partners`
--

DROP TABLE IF EXISTS `mingalarpar_partners`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_partners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `business_id` bigint(20) unsigned NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `tier_discounts` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`tier_discounts`)),
  `max_discount` bigint(20) DEFAULT NULL,
  `min_spend` bigint(20) DEFAULT NULL,
  `monthly_limit_per_user` int(10) unsigned DEFAULT NULL,
  `daily_limit_per_user` int(10) unsigned DEFAULT 1,
  `note` varchar(500) DEFAULT NULL,
  `joined_at` timestamp NULL DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mingalarpar_partners_business_id_unique` (`business_id`),
  KEY `mingalarpar_partners_is_active_status_index` (`is_active`,`status`),
  CONSTRAINT `mingalarpar_partners_business_id_foreign` FOREIGN KEY (`business_id`) REFERENCES `businesses` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_redemptions`
--

DROP TABLE IF EXISTS `mingalarpar_redemptions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_redemptions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `card_id` bigint(20) unsigned DEFAULT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `business_id` bigint(20) unsigned DEFAULT NULL,
  `partner_id` bigint(20) unsigned DEFAULT NULL,
  `offer_id` bigint(20) unsigned DEFAULT NULL,
  `tier_key` varchar(20) NOT NULL,
  `tier_name` varchar(60) NOT NULL,
  `bill_amount` bigint(20) NOT NULL,
  `base_discount_percent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `bonus_discount_percent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `discount_percent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `discount_amount` bigint(20) NOT NULL,
  `final_amount` bigint(20) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'confirmed',
  `verified_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `note` varchar(255) DEFAULT NULL,
  `redeemed_at` timestamp NOT NULL,
  `voided_at` timestamp NULL DEFAULT NULL,
  `voided_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `void_reason` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `mingalarpar_redemptions_partner_id_foreign` (`partner_id`),
  KEY `mingalarpar_redemptions_offer_id_foreign` (`offer_id`),
  KEY `mingalarpar_redemptions_verified_by_user_id_foreign` (`verified_by_user_id`),
  KEY `mingalarpar_redemptions_voided_by_user_id_foreign` (`voided_by_user_id`),
  KEY `mingalarpar_redemptions_user_id_redeemed_at_index` (`user_id`,`redeemed_at`),
  KEY `mingalarpar_redemptions_business_id_redeemed_at_index` (`business_id`,`redeemed_at`),
  KEY `mingalarpar_redemptions_card_id_redeemed_at_index` (`card_id`,`redeemed_at`),
  KEY `mingalarpar_redemptions_status_redeemed_at_index` (`status`,`redeemed_at`),
  CONSTRAINT `mingalarpar_redemptions_business_id_foreign` FOREIGN KEY (`business_id`) REFERENCES `businesses` (`id`) ON DELETE SET NULL,
  CONSTRAINT `mingalarpar_redemptions_card_id_foreign` FOREIGN KEY (`card_id`) REFERENCES `mingalarpar_cards` (`id`) ON DELETE SET NULL,
  CONSTRAINT `mingalarpar_redemptions_offer_id_foreign` FOREIGN KEY (`offer_id`) REFERENCES `mingalarpar_offers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `mingalarpar_redemptions_partner_id_foreign` FOREIGN KEY (`partner_id`) REFERENCES `mingalarpar_partners` (`id`) ON DELETE SET NULL,
  CONSTRAINT `mingalarpar_redemptions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `mingalarpar_redemptions_verified_by_user_id_foreign` FOREIGN KEY (`verified_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `mingalarpar_redemptions_voided_by_user_id_foreign` FOREIGN KEY (`voided_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mingalarpar_tiers`
--

DROP TABLE IF EXISTS `mingalarpar_tiers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mingalarpar_tiers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `key` varchar(20) NOT NULL,
  `name` varchar(60) NOT NULL,
  `rank` smallint(5) unsigned NOT NULL DEFAULT 0,
  `color` varchar(9) NOT NULL DEFAULT '#9CA3AF',
  `discount_percent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `max_discount` bigint(20) DEFAULT NULL,
  `min_spend` bigint(20) NOT NULL DEFAULT 0,
  `monthly_usage_limit` int(10) unsigned DEFAULT NULL,
  `yearly_price` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `perks` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`perks`)),
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mingalarpar_tiers_key_unique` (`key`),
  KEY `mingalarpar_tiers_is_active_rank_index` (`is_active`,`rank`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mini_app_connections`
--

DROP TABLE IF EXISTS `mini_app_connections`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mini_app_connections` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `consumer_slug` varchar(60) NOT NULL DEFAULT '*',
  `provider_slug` varchar(60) DEFAULT NULL,
  `capability` varchar(120) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `note` varchar(255) DEFAULT NULL,
  `paused_at` timestamp NULL DEFAULT NULL,
  `paused_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mini_app_conn_consumer_cap_unique` (`consumer_slug`,`capability`),
  KEY `mini_app_conn_cap_status_index` (`capability`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mini_app_event_logs`
--

DROP TABLE IF EXISTS `mini_app_event_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mini_app_event_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `reference` varchar(40) NOT NULL,
  `event` varchar(120) NOT NULL,
  `publisher_slug` varchar(60) DEFAULT NULL,
  `listener_slug` varchar(60) DEFAULT NULL,
  `listener` varchar(120) NOT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`payload`)),
  `status` varchar(16) NOT NULL,
  `error` varchar(500) DEFAULT NULL,
  `duration_ms` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `mini_app_event_status_index` (`event`,`status`),
  KEY `mini_app_event_reference_index` (`reference`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mini_app_intents`
--

DROP TABLE IF EXISTS `mini_app_intents`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mini_app_intents` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `reference` varchar(40) NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `consumer_slug` varchar(60) DEFAULT NULL,
  `provider_slug` varchar(60) DEFAULT NULL,
  `capability` varchar(120) NOT NULL,
  `payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`payload`)),
  `idempotency_key` varchar(120) DEFAULT NULL,
  `fingerprint` varchar(64) DEFAULT NULL,
  `status` varchar(16) NOT NULL,
  `message` varchar(255) DEFAULT NULL,
  `result` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`result`)),
  `error` varchar(500) DEFAULT NULL,
  `duration_ms` int(10) unsigned NOT NULL DEFAULT 0,
  `request_id` varchar(64) DEFAULT NULL,
  `financial` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mini_app_intents_reference_unique` (`reference`),
  KEY `mini_app_intent_cap_status_index` (`capability`,`status`),
  KEY `mini_app_intent_user_created_index` (`user_id`,`created_at`),
  KEY `mini_app_intent_prov_created_index` (`provider_slug`,`created_at`),
  KEY `mini_app_intent_key_index` (`idempotency_key`),
  CONSTRAINT `mini_app_intents_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `mini_apps`
--

DROP TABLE IF EXISTS `mini_apps`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `mini_apps` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(80) NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` varchar(300) DEFAULT NULL,
  `module` varchar(60) DEFAULT NULL,
  `version` varchar(20) DEFAULT NULL,
  `icon` varchar(60) NOT NULL DEFAULT 'apps',
  `color` varchar(9) NOT NULL DEFAULT '#3390EC',
  `position` int(11) NOT NULL DEFAULT 0,
  `capabilities` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`capabilities`)),
  `links` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`links`)),
  `entities` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`entities`)),
  `related_apps` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`related_apps`)),
  `status_provider` varchar(180) DEFAULT NULL,
  `financial` tinyint(1) NOT NULL DEFAULT 0,
  `synced_at` timestamp NULL DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `application_category_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mini_apps_slug_unique` (`slug`),
  KEY `mini_apps_is_active_position_index` (`is_active`,`position`),
  KEY `mini_apps_module_index` (`module`),
  KEY `mini_apps_category_index` (`application_category_id`),
  CONSTRAINT `mini_apps_application_category_id_foreign` FOREIGN KEY (`application_category_id`) REFERENCES `application_categories` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `moment_audience`
--

DROP TABLE IF EXISTS `moment_audience`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `moment_audience` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `moment_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `moment_audience_moment_id_user_id_unique` (`moment_id`,`user_id`),
  KEY `moment_audience_user_id_foreign` (`user_id`),
  CONSTRAINT `moment_audience_moment_id_foreign` FOREIGN KEY (`moment_id`) REFERENCES `moments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `moment_audience_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `moment_comments`
--

DROP TABLE IF EXISTS `moment_comments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `moment_comments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `moment_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `parent_id` bigint(20) unsigned DEFAULT NULL,
  `reply_to_user_id` bigint(20) unsigned DEFAULT NULL,
  `body` varchar(1000) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `moment_comments_user_id_foreign` (`user_id`),
  KEY `moment_comments_parent_id_foreign` (`parent_id`),
  KEY `moment_comments_moment_id_id_index` (`moment_id`,`id`),
  KEY `moment_comments_reply_to_user_id_foreign` (`reply_to_user_id`),
  CONSTRAINT `moment_comments_moment_id_foreign` FOREIGN KEY (`moment_id`) REFERENCES `moments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `moment_comments_parent_id_foreign` FOREIGN KEY (`parent_id`) REFERENCES `moment_comments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `moment_comments_reply_to_user_id_foreign` FOREIGN KEY (`reply_to_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `moment_comments_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `moment_media`
--

DROP TABLE IF EXISTS `moment_media`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `moment_media` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `moment_id` bigint(20) unsigned NOT NULL,
  `path` varchar(500) NOT NULL,
  `mime` varchar(120) DEFAULT NULL,
  `type` varchar(20) NOT NULL DEFAULT 'image',
  `size` bigint(20) DEFAULT NULL,
  `width` int(10) unsigned DEFAULT NULL,
  `height` int(10) unsigned DEFAULT NULL,
  `position` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `moment_media_moment_id_position_index` (`moment_id`,`position`),
  CONSTRAINT `moment_media_moment_id_foreign` FOREIGN KEY (`moment_id`) REFERENCES `moments` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `moment_mentions`
--

DROP TABLE IF EXISTS `moment_mentions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `moment_mentions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `moment_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `moment_mentions_moment_id_user_id_unique` (`moment_id`,`user_id`),
  KEY `moment_mentions_user_id_foreign` (`user_id`),
  CONSTRAINT `moment_mentions_moment_id_foreign` FOREIGN KEY (`moment_id`) REFERENCES `moments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `moment_mentions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `moment_reactions`
--

DROP TABLE IF EXISTS `moment_reactions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `moment_reactions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `moment_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `type` varchar(20) NOT NULL DEFAULT 'like',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `moment_reactions_moment_id_user_id_unique` (`moment_id`,`user_id`),
  KEY `moment_reactions_user_id_foreign` (`user_id`),
  CONSTRAINT `moment_reactions_moment_id_foreign` FOREIGN KEY (`moment_id`) REFERENCES `moments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `moment_reactions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `moment_reminders`
--

DROP TABLE IF EXISTS `moment_reminders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `moment_reminders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `moment_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `moment_reminders_moment_id_user_id_unique` (`moment_id`,`user_id`),
  KEY `moment_reminders_user_id_foreign` (`user_id`),
  CONSTRAINT `moment_reminders_moment_id_foreign` FOREIGN KEY (`moment_id`) REFERENCES `moments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `moment_reminders_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `moments`
--

DROP TABLE IF EXISTS `moments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `moments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `booking_event_id` bigint(20) unsigned DEFAULT NULL,
  `body` text DEFAULT NULL,
  `location_name` varchar(120) DEFAULT NULL,
  `location_lat` decimal(10,7) DEFAULT NULL,
  `location_lng` decimal(10,7) DEFAULT NULL,
  `visibility` varchar(20) NOT NULL DEFAULT 'everyone',
  `pinned_at` timestamp NULL DEFAULT NULL,
  `reactions_count` int(10) unsigned NOT NULL DEFAULT 0,
  `comments_count` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `moments_user_id_created_at_index` (`user_id`,`created_at`),
  KEY `moments_visibility_created_at_index` (`visibility`,`created_at`),
  KEY `moments_event_wall_index` (`booking_event_id`,`id`),
  CONSTRAINT `moments_booking_event_id_foreign` FOREIGN KEY (`booking_event_id`) REFERENCES `booking_events` (`id`) ON DELETE SET NULL,
  CONSTRAINT `moments_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `music_play_events`
--

DROP TABLE IF EXISTS `music_play_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `music_play_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint(20) unsigned NOT NULL,
  `vendor_id` bigint(20) unsigned DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `kind` varchar(10) NOT NULL,
  `royalty_eligible` tinyint(1) NOT NULL DEFAULT 0,
  `ip_hash` varchar(64) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `music_play_events_user_id_foreign` (`user_id`),
  KEY `music_play_events_product_id_created_at_index` (`product_id`,`created_at`),
  KEY `music_play_events_vendor_id_created_at_index` (`vendor_id`,`created_at`),
  KEY `music_play_events_product_id_user_id_kind_created_at_index` (`product_id`,`user_id`,`kind`,`created_at`),
  CONSTRAINT `music_play_events_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `music_play_events_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `music_play_events_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `music_royalty_entries`
--

DROP TABLE IF EXISTS `music_royalty_entries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `music_royalty_entries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `vendor_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `play_event_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `amount` bigint(20) NOT NULL,
  `currency` varchar(3) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `paid_at` timestamp NULL DEFAULT NULL,
  `wallet_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `music_royalty_entries_play_event_id_unique` (`play_event_id`),
  KEY `music_royalty_entries_product_id_foreign` (`product_id`),
  KEY `music_royalty_entries_user_id_foreign` (`user_id`),
  KEY `music_royalty_entries_wallet_transaction_id_foreign` (`wallet_transaction_id`),
  KEY `music_royalty_entries_vendor_id_status_index` (`vendor_id`,`status`),
  KEY `music_royalty_entries_status_id_index` (`status`,`id`),
  CONSTRAINT `music_royalty_entries_play_event_id_foreign` FOREIGN KEY (`play_event_id`) REFERENCES `music_play_events` (`id`) ON DELETE CASCADE,
  CONSTRAINT `music_royalty_entries_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `music_royalty_entries_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `music_royalty_entries_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `music_royalty_entries_wallet_transaction_id_foreign` FOREIGN KEY (`wallet_transaction_id`) REFERENCES `wallet_transactions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `music_tips`
--

DROP TABLE IF EXISTS `music_tips`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `music_tips` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `vendor_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned DEFAULT NULL,
  `amount` bigint(20) NOT NULL,
  `fee` bigint(20) NOT NULL DEFAULT 0,
  `net_amount` bigint(20) NOT NULL,
  `currency` varchar(3) NOT NULL,
  `message` varchar(255) DEFAULT NULL,
  `anonymous` tinyint(1) NOT NULL DEFAULT 0,
  `out_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `in_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `music_tips_user_id_foreign` (`user_id`),
  KEY `music_tips_product_id_foreign` (`product_id`),
  KEY `music_tips_out_transaction_id_foreign` (`out_transaction_id`),
  KEY `music_tips_in_transaction_id_foreign` (`in_transaction_id`),
  KEY `music_tips_vendor_id_created_at_index` (`vendor_id`,`created_at`),
  CONSTRAINT `music_tips_in_transaction_id_foreign` FOREIGN KEY (`in_transaction_id`) REFERENCES `wallet_transactions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `music_tips_out_transaction_id_foreign` FOREIGN KEY (`out_transaction_id`) REFERENCES `wallet_transactions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `music_tips_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE SET NULL,
  CONSTRAINT `music_tips_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `music_tips_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `notification_preferences`
--

DROP TABLE IF EXISTS `notification_preferences`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `notification_preferences` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `channel` varchar(20) NOT NULL DEFAULT 'in_app',
  `type_key` varchar(80) NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `notification_preferences_pair_unique` (`user_id`,`channel`,`type_key`),
  CONSTRAINT `notification_preferences_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `order_events`
--

DROP TABLE IF EXISTS `order_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `order_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `vendor_order_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(30) NOT NULL,
  `note` varchar(500) DEFAULT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `order_events_actor_id_foreign` (`actor_id`),
  KEY `order_events_order_id_id_index` (`order_id`,`id`),
  KEY `order_events_vendor_order_id_id_index` (`vendor_order_id`,`id`),
  CONSTRAINT `order_events_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `order_events_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `order_events_vendor_order_id_foreign` FOREIGN KEY (`vendor_order_id`) REFERENCES `vendor_orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `order_item_royalty_splits`
--

DROP TABLE IF EXISTS `order_item_royalty_splits`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `order_item_royalty_splits` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `order_item_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `publisher_id` bigint(20) unsigned DEFAULT NULL,
  `role` varchar(32) NOT NULL,
  `label` varchar(160) DEFAULT NULL,
  `share_bps` smallint(5) unsigned NOT NULL DEFAULT 0,
  `amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `status` varchar(16) NOT NULL DEFAULT 'pending',
  `wallet_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `order_item_royalty_splits_user_id_foreign` (`user_id`),
  KEY `order_item_royalty_splits_publisher_id_foreign` (`publisher_id`),
  KEY `order_item_royalty_splits_wallet_transaction_id_foreign` (`wallet_transaction_id`),
  KEY `order_item_royalty_splits_order_id_status_index` (`order_id`,`status`),
  KEY `order_item_royalty_splits_order_item_id_status_index` (`order_item_id`,`status`),
  CONSTRAINT `order_item_royalty_splits_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `order_item_royalty_splits_order_item_id_foreign` FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`) ON DELETE CASCADE,
  CONSTRAINT `order_item_royalty_splits_publisher_id_foreign` FOREIGN KEY (`publisher_id`) REFERENCES `publishers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `order_item_royalty_splits_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `order_item_royalty_splits_wallet_transaction_id_foreign` FOREIGN KEY (`wallet_transaction_id`) REFERENCES `wallet_transactions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `order_items`
--

DROP TABLE IF EXISTS `order_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `order_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `vendor_order_id` bigint(20) unsigned DEFAULT NULL,
  `product_id` bigint(20) unsigned DEFAULT NULL,
  `product_variant_id` bigint(20) unsigned DEFAULT NULL,
  `product_type` varchar(20) NOT NULL DEFAULT 'physical',
  `name` varchar(160) NOT NULL,
  `variant_name` varchar(160) DEFAULT NULL,
  `options` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`options`)),
  `sku` varchar(80) DEFAULT NULL,
  `unit_price` bigint(20) NOT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `line_total` bigint(20) NOT NULL,
  `seller_discount` bigint(20) NOT NULL DEFAULT 0,
  `platform_discount` bigint(20) NOT NULL DEFAULT 0,
  `meta` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`meta`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `vendor_id` bigint(20) unsigned DEFAULT NULL,
  `contributor_id` bigint(20) unsigned DEFAULT NULL,
  `commission_amount` bigint(20) NOT NULL DEFAULT 0,
  `vendor_amount` bigint(20) NOT NULL DEFAULT 0,
  `royalty_total` bigint(20) unsigned NOT NULL DEFAULT 0,
  `payout_status` varchar(20) NOT NULL DEFAULT 'pending',
  PRIMARY KEY (`id`),
  KEY `order_items_order_id_foreign` (`order_id`),
  KEY `order_items_product_id_foreign` (`product_id`),
  KEY `order_items_vendor_id_payout_status_index` (`vendor_id`,`payout_status`),
  KEY `order_items_product_variant_id_foreign` (`product_variant_id`),
  KEY `order_items_vendor_order_id_id_index` (`vendor_order_id`,`id`),
  KEY `order_items_contributor_id_foreign` (`contributor_id`),
  CONSTRAINT `order_items_contributor_id_foreign` FOREIGN KEY (`contributor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `order_items_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `order_items_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE SET NULL,
  CONSTRAINT `order_items_product_variant_id_foreign` FOREIGN KEY (`product_variant_id`) REFERENCES `product_variants` (`id`) ON DELETE SET NULL,
  CONSTRAINT `order_items_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE SET NULL,
  CONSTRAINT `order_items_vendor_order_id_foreign` FOREIGN KEY (`vendor_order_id`) REFERENCES `vendor_orders` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `orders`
--

DROP TABLE IF EXISTS `orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `orders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `number` varchar(40) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `payment_status` varchar(20) NOT NULL DEFAULT 'unpaid',
  `fulfillment_type` varchar(20) NOT NULL DEFAULT 'delivery',
  `scheduled_for` timestamp NULL DEFAULT NULL,
  `contact_phone` varchar(40) DEFAULT NULL,
  `subtotal` bigint(20) NOT NULL,
  `shipping_fee` bigint(20) NOT NULL DEFAULT 0,
  `discount_total` bigint(20) NOT NULL DEFAULT 0,
  `membership_discount` bigint(20) NOT NULL DEFAULT 0,
  `coupon_discount` bigint(20) NOT NULL DEFAULT 0,
  `shop_coupon_discount` bigint(20) NOT NULL DEFAULT 0,
  `points_redeemed` int(10) unsigned NOT NULL DEFAULT 0,
  `points_discount` bigint(20) NOT NULL DEFAULT 0,
  `points_earned` int(10) unsigned NOT NULL DEFAULT 0,
  `total` bigint(20) NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `payment_method_id` bigint(20) unsigned DEFAULT NULL,
  `shipping_address_id` bigint(20) unsigned DEFAULT NULL,
  `coupon_id` bigint(20) unsigned DEFAULT NULL,
  `coupon_code` varchar(40) DEFAULT NULL,
  `shipping_address` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shipping_address`)),
  `note` varchar(500) DEFAULT NULL,
  `discount_details` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`discount_details`)),
  `shop_coupons` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shop_coupons`)),
  `placed_at` timestamp NULL DEFAULT NULL,
  `payment_due_at` timestamp NULL DEFAULT NULL,
  `stock_reserved_at` timestamp NULL DEFAULT NULL,
  `stock_released_at` timestamp NULL DEFAULT NULL,
  `paid_at` timestamp NULL DEFAULT NULL,
  `points_awarded_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `shipping_details` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shipping_details`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `orders_number_unique` (`number`),
  KEY `orders_payment_method_id_foreign` (`payment_method_id`),
  KEY `orders_user_id_id_index` (`user_id`,`id`),
  KEY `orders_status_created_at_index` (`status`,`created_at`),
  KEY `orders_coupon_id_foreign` (`coupon_id`),
  KEY `orders_unpaid_due_index` (`status`,`payment_status`,`payment_due_at`),
  KEY `orders_shipping_address_id_foreign` (`shipping_address_id`),
  KEY `orders_fulfillment_type_created_at_index` (`fulfillment_type`,`created_at`),
  CONSTRAINT `orders_coupon_id_foreign` FOREIGN KEY (`coupon_id`) REFERENCES `coupons` (`id`) ON DELETE SET NULL,
  CONSTRAINT `orders_payment_method_id_foreign` FOREIGN KEY (`payment_method_id`) REFERENCES `payment_methods` (`id`) ON DELETE SET NULL,
  CONSTRAINT `orders_shipping_address_id_foreign` FOREIGN KEY (`shipping_address_id`) REFERENCES `user_addresses` (`id`) ON DELETE SET NULL,
  CONSTRAINT `orders_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `organization_applications`
--

DROP TABLE IF EXISTS `organization_applications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `organization_applications` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `app` varchar(40) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'enabled',
  `enabled_at` timestamp NULL DEFAULT NULL,
  `disabled_at` timestamp NULL DEFAULT NULL,
  `changed_by_member_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `organization_applications_pair_unique` (`workspace_id`,`app`),
  KEY `organization_applications_changed_by_member_id_foreign` (`changed_by_member_id`),
  KEY `organization_applications_status_index` (`workspace_id`,`status`),
  CONSTRAINT `organization_applications_changed_by_member_id_foreign` FOREIGN KEY (`changed_by_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `organization_applications_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `organization_branches`
--

DROP TABLE IF EXISTS `organization_branches`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `organization_branches` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `name` varchar(160) NOT NULL,
  `code` varchar(40) DEFAULT NULL,
  `phone` varchar(40) DEFAULT NULL,
  `email` varchar(160) DEFAULT NULL,
  `address` varchar(300) DEFAULT NULL,
  `city` varchar(120) DEFAULT NULL,
  `timezone` varchar(64) DEFAULT NULL,
  `is_headquarters` tinyint(1) NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `organization_branches_code_unique` (`workspace_id`,`code`),
  KEY `organization_branches_status_index` (`workspace_id`,`status`),
  CONSTRAINT `organization_branches_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `organization_departments`
--

DROP TABLE IF EXISTS `organization_departments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `organization_departments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `branch_id` bigint(20) unsigned DEFAULT NULL,
  `parent_department_id` bigint(20) unsigned DEFAULT NULL,
  `name` varchar(160) NOT NULL,
  `code` varchar(40) DEFAULT NULL,
  `description` varchar(500) DEFAULT NULL,
  `head_member_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `organization_departments_code_unique` (`workspace_id`,`code`),
  KEY `organization_departments_branch_id_foreign` (`branch_id`),
  KEY `organization_departments_head_member_id_foreign` (`head_member_id`),
  KEY `organization_departments_status_index` (`workspace_id`,`status`),
  KEY `organization_departments_branch_index` (`workspace_id`,`branch_id`),
  KEY `organization_departments_parent_index` (`parent_department_id`),
  CONSTRAINT `organization_departments_branch_id_foreign` FOREIGN KEY (`branch_id`) REFERENCES `organization_branches` (`id`) ON DELETE SET NULL,
  CONSTRAINT `organization_departments_head_member_id_foreign` FOREIGN KEY (`head_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `organization_departments_parent_department_id_foreign` FOREIGN KEY (`parent_department_id`) REFERENCES `organization_departments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `organization_departments_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `organization_invitations`
--

DROP TABLE IF EXISTS `organization_invitations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `organization_invitations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `invited_by` bigint(20) unsigned DEFAULT NULL,
  `email` varchar(160) DEFAULT NULL,
  `phone` varchar(40) DEFAULT NULL,
  `role` varchar(20) NOT NULL DEFAULT 'viewer',
  `job_title` varchar(120) DEFAULT NULL,
  `token_hash` varchar(64) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `expires_at` timestamp NULL DEFAULT NULL,
  `accepted_at` timestamp NULL DEFAULT NULL,
  `revoked_at` timestamp NULL DEFAULT NULL,
  `accepted_member_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `organization_invitations_token_hash_unique` (`token_hash`),
  KEY `organization_invitations_invited_by_foreign` (`invited_by`),
  KEY `organization_invitations_accepted_member_id_foreign` (`accepted_member_id`),
  KEY `organization_invitations_status_index` (`workspace_id`,`status`),
  KEY `organization_invitations_email_index` (`email`),
  KEY `organization_invitations_phone_index` (`phone`),
  CONSTRAINT `organization_invitations_accepted_member_id_foreign` FOREIGN KEY (`accepted_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `organization_invitations_invited_by_foreign` FOREIGN KEY (`invited_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `organization_invitations_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `organization_team_members`
--

DROP TABLE IF EXISTS `organization_team_members`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `organization_team_members` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `team_id` bigint(20) unsigned NOT NULL,
  `member_id` bigint(20) unsigned NOT NULL,
  `role` varchar(20) NOT NULL DEFAULT 'member',
  `joined_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `organization_team_members_pair_unique` (`team_id`,`member_id`),
  KEY `organization_team_members_member_index` (`member_id`),
  CONSTRAINT `organization_team_members_member_id_foreign` FOREIGN KEY (`member_id`) REFERENCES `suite_members` (`id`) ON DELETE CASCADE,
  CONSTRAINT `organization_team_members_team_id_foreign` FOREIGN KEY (`team_id`) REFERENCES `organization_teams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `organization_teams`
--

DROP TABLE IF EXISTS `organization_teams`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `organization_teams` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `department_id` bigint(20) unsigned DEFAULT NULL,
  `branch_id` bigint(20) unsigned DEFAULT NULL,
  `name` varchar(160) NOT NULL,
  `code` varchar(40) DEFAULT NULL,
  `description` varchar(500) DEFAULT NULL,
  `lead_member_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `organization_teams_code_unique` (`workspace_id`,`code`),
  KEY `organization_teams_department_id_foreign` (`department_id`),
  KEY `organization_teams_branch_id_foreign` (`branch_id`),
  KEY `organization_teams_lead_member_id_foreign` (`lead_member_id`),
  KEY `organization_teams_status_index` (`workspace_id`,`status`),
  KEY `organization_teams_department_index` (`workspace_id`,`department_id`),
  CONSTRAINT `organization_teams_branch_id_foreign` FOREIGN KEY (`branch_id`) REFERENCES `organization_branches` (`id`) ON DELETE SET NULL,
  CONSTRAINT `organization_teams_department_id_foreign` FOREIGN KEY (`department_id`) REFERENCES `organization_departments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `organization_teams_lead_member_id_foreign` FOREIGN KEY (`lead_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `organization_teams_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `outbox_events`
--

DROP TABLE IF EXISTS `outbox_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `outbox_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event` varchar(120) NOT NULL,
  `payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`payload`)),
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `attempts` int(10) unsigned NOT NULL DEFAULT 0,
  `available_at` datetime DEFAULT NULL,
  `published_at` datetime DEFAULT NULL,
  `last_error` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `outbox_events_status_available_index` (`status`,`available_at`),
  KEY `outbox_events_event_index` (`event`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `party_addresses`
--

DROP TABLE IF EXISTS `party_addresses`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `party_addresses` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `party_id` bigint(20) unsigned NOT NULL,
  `kind` varchar(20) NOT NULL DEFAULT 'other',
  `line1` varchar(200) DEFAULT NULL,
  `line2` varchar(200) DEFAULT NULL,
  `city` varchar(120) DEFAULT NULL,
  `region` varchar(120) DEFAULT NULL,
  `postal_code` varchar(20) DEFAULT NULL,
  `country_code` varchar(2) DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `party_addresses_party_id_foreign` (`party_id`),
  KEY `party_addresses_party_index` (`workspace_id`,`party_id`),
  CONSTRAINT `party_addresses_party_id_foreign` FOREIGN KEY (`party_id`) REFERENCES `accounting_parties` (`id`) ON DELETE CASCADE,
  CONSTRAINT `party_addresses_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `party_contact_channels`
--

DROP TABLE IF EXISTS `party_contact_channels`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `party_contact_channels` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `party_id` bigint(20) unsigned NOT NULL,
  `type` varchar(20) NOT NULL DEFAULT 'phone',
  `value` varchar(160) NOT NULL,
  `label` varchar(60) DEFAULT NULL,
  `is_primary` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `party_contact_channels_party_id_foreign` (`party_id`),
  KEY `party_contact_channels_party_index` (`workspace_id`,`party_id`,`type`),
  CONSTRAINT `party_contact_channels_party_id_foreign` FOREIGN KEY (`party_id`) REFERENCES `accounting_parties` (`id`) ON DELETE CASCADE,
  CONSTRAINT `party_contact_channels_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `payment_methods`
--

DROP TABLE IF EXISTS `payment_methods`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `payment_methods` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `type` varchar(20) NOT NULL,
  `provider` varchar(40) NOT NULL DEFAULT 'mock',
  `token` varchar(191) NOT NULL,
  `brand` varchar(40) DEFAULT NULL,
  `last4` varchar(4) DEFAULT NULL,
  `holder_name` varchar(120) DEFAULT NULL,
  `exp_month` tinyint(3) unsigned DEFAULT NULL,
  `exp_year` smallint(5) unsigned DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `receipt_path` varchar(255) DEFAULT NULL,
  `review_note` varchar(255) DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `reviewed_by` bigint(20) unsigned DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `payment_methods_token_unique` (`token`),
  KEY `payment_methods_user_id_is_default_index` (`user_id`,`is_default`),
  KEY `payment_methods_user_id_status_index` (`user_id`,`status`),
  KEY `payment_methods_reviewed_by_foreign` (`reviewed_by`),
  CONSTRAINT `payment_methods_reviewed_by_foreign` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `payment_methods_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `payment_settlements`
--

DROP TABLE IF EXISTS `payment_settlements`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `payment_settlements` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `payment_id` bigint(20) unsigned NOT NULL,
  `module` varchar(40) NOT NULL,
  `event` varchar(80) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'settled',
  `amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `commission_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'ATT',
  `reference` varchar(96) DEFAULT NULL,
  `handler` varchar(120) DEFAULT NULL,
  `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `error` varchar(500) DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `settled_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `payment_settlements_payment_id_unique` (`payment_id`),
  KEY `payment_settlements_module_status_index` (`module`,`status`),
  KEY `payment_settlements_status_created_at_index` (`status`,`created_at`),
  KEY `payment_settlements_module_index` (`module`),
  KEY `payment_settlements_event_index` (`event`),
  KEY `payment_settlements_status_index` (`status`),
  KEY `payment_settlements_reference_index` (`reference`),
  CONSTRAINT `payment_settlements_payment_id_foreign` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `payments`
--

DROP TABLE IF EXISTS `payments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `payments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `payment_method_id` bigint(20) unsigned DEFAULT NULL,
  `gateway` varchar(40) NOT NULL,
  `gateway_reference` varchar(191) DEFAULT NULL,
  `reference` varchar(40) DEFAULT NULL,
  `receipt_path` varchar(255) DEFAULT NULL,
  `amount` bigint(20) NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'ATT',
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `description` varchar(255) DEFAULT NULL,
  `subject_type` varchar(255) DEFAULT NULL,
  `subject_id` bigint(20) unsigned DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `failure_reason` varchar(255) DEFAULT NULL,
  `review_note` varchar(255) DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `reviewed_by` bigint(20) unsigned DEFAULT NULL,
  `paid_at` timestamp NULL DEFAULT NULL,
  `refunded_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `reported_at` timestamp NULL DEFAULT NULL,
  `confirmed_at` timestamp NULL DEFAULT NULL,
  `confirmed_by` bigint(20) unsigned DEFAULT NULL,
  `channel_reference` varchar(191) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `payments_gateway_reference_unique` (`gateway_reference`),
  UNIQUE KEY `payments_reference_unique` (`reference`),
  KEY `payments_payment_method_id_foreign` (`payment_method_id`),
  KEY `payments_user_id_id_index` (`user_id`,`id`),
  KEY `payments_status_created_at_index` (`status`,`created_at`),
  KEY `payments_reviewed_by_foreign` (`reviewed_by`),
  KEY `idx_payments_subject_status` (`subject_type`,`subject_id`,`status`),
  KEY `payments_confirmed_by_foreign` (`confirmed_by`),
  KEY `payments_gateway_status_created_at_index` (`gateway`,`status`,`created_at`),
  CONSTRAINT `payments_confirmed_by_foreign` FOREIGN KEY (`confirmed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `payments_payment_method_id_foreign` FOREIGN KEY (`payment_method_id`) REFERENCES `payment_methods` (`id`) ON DELETE SET NULL,
  CONSTRAINT `payments_reviewed_by_foreign` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `payments_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `personal_access_tokens`
--

DROP TABLE IF EXISTS `personal_access_tokens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `personal_access_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `tokenable_type` varchar(255) NOT NULL,
  `tokenable_id` bigint(20) unsigned NOT NULL,
  `name` text NOT NULL,
  `token` varchar(64) NOT NULL,
  `abilities` text DEFAULT NULL,
  `session_id` varchar(64) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `last_used_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `personal_access_tokens_token_unique` (`token`),
  KEY `personal_access_tokens_tokenable_type_tokenable_id_index` (`tokenable_type`,`tokenable_id`),
  KEY `personal_access_tokens_expires_at_index` (`expires_at`),
  KEY `personal_access_tokens_session_id_index` (`session_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `phone_otps`
--

DROP TABLE IF EXISTS `phone_otps`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `phone_otps` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `phone` varchar(20) DEFAULT NULL,
  `email` varchar(255) DEFAULT NULL,
  `name` varchar(255) DEFAULT NULL,
  `code_hash` varchar(255) NOT NULL,
  `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `expires_at` timestamp NOT NULL,
  `consumed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `phone_otps_phone_index` (`phone`),
  KEY `phone_otps_email_index` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `pointbid_auction_bids`
--

DROP TABLE IF EXISTS `pointbid_auction_bids`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `pointbid_auction_bids` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `pointbid_auction_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `kind` varchar(12) NOT NULL DEFAULT 'bid',
  `amount` bigint(20) unsigned NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `placed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `pointbid_auction_bids_pointbid_auction_id_amount_index` (`pointbid_auction_id`,`amount`),
  KEY `pointbid_auction_bids_pointbid_auction_id_status_index` (`pointbid_auction_id`,`status`),
  KEY `pointbid_auction_bids_user_id_status_index` (`user_id`,`status`),
  CONSTRAINT `pointbid_auction_bids_pointbid_auction_id_foreign` FOREIGN KEY (`pointbid_auction_id`) REFERENCES `pointbid_auctions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pointbid_auction_bids_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `pointbid_auctions`
--

DROP TABLE IF EXISTS `pointbid_auctions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `pointbid_auctions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `marketplace_listing_id` bigint(20) unsigned NOT NULL,
  `seller_id` bigint(20) unsigned NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'open',
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `starting_bid` bigint(20) unsigned NOT NULL,
  `min_increment` bigint(20) unsigned NOT NULL DEFAULT 1000,
  `reserve_price_encrypted` text DEFAULT NULL,
  `buy_now_price` bigint(20) unsigned DEFAULT NULL,
  `allow_buy_now` tinyint(1) NOT NULL DEFAULT 1,
  `starts_at` timestamp NULL DEFAULT NULL,
  `ends_at` timestamp NULL DEFAULT NULL,
  `current_bid` bigint(20) unsigned DEFAULT NULL,
  `current_bid_id` bigint(20) unsigned DEFAULT NULL,
  `winning_bid_id` bigint(20) unsigned DEFAULT NULL,
  `winner_id` bigint(20) unsigned DEFAULT NULL,
  `bids_count` int(10) unsigned NOT NULL DEFAULT 0,
  `extension_count` smallint(5) unsigned NOT NULL DEFAULT 0,
  `closed_at` timestamp NULL DEFAULT NULL,
  `settled_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `close_reason` varchar(40) DEFAULT NULL,
  `ending_notice_sent_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `pointbid_auctions_marketplace_listing_id_status_index` (`marketplace_listing_id`,`status`),
  KEY `pointbid_auctions_status_ends_at_index` (`status`,`ends_at`),
  KEY `pointbid_auctions_seller_id_status_index` (`seller_id`,`status`),
  KEY `pointbid_auctions_winner_id_status_index` (`winner_id`,`status`),
  KEY `pointbid_auctions_ending_notice_index` (`status`,`ending_notice_sent_at`),
  CONSTRAINT `pointbid_auctions_marketplace_listing_id_foreign` FOREIGN KEY (`marketplace_listing_id`) REFERENCES `marketplace_listings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pointbid_auctions_seller_id_foreign` FOREIGN KEY (`seller_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pointbid_auctions_winner_id_foreign` FOREIGN KEY (`winner_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `pointbid_audit_events`
--

DROP TABLE IF EXISTS `pointbid_audit_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `pointbid_audit_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `action` varchar(80) NOT NULL,
  `subject_type` varchar(80) DEFAULT NULL,
  `subject_id` bigint(20) unsigned DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `pointbid_audit_events_actor_id_foreign` (`actor_id`),
  KEY `pointbid_audit_events_subject_type_subject_id_index` (`subject_type`,`subject_id`),
  KEY `pointbid_audit_events_action_created_at_index` (`action`,`created_at`),
  CONSTRAINT `pointbid_audit_events_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `pointbid_dispute_messages`
--

DROP TABLE IF EXISTS `pointbid_dispute_messages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `pointbid_dispute_messages` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `pointbid_dispute_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `body` text NOT NULL,
  `internal` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `pointbid_dispute_messages_user_id_foreign` (`user_id`),
  KEY `pointbid_dispute_messages_pointbid_dispute_id_internal_index` (`pointbid_dispute_id`,`internal`),
  CONSTRAINT `pointbid_dispute_messages_pointbid_dispute_id_foreign` FOREIGN KEY (`pointbid_dispute_id`) REFERENCES `pointbid_disputes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pointbid_dispute_messages_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `pointbid_disputes`
--

DROP TABLE IF EXISTS `pointbid_disputes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `pointbid_disputes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `pointbid_private_transaction_id` bigint(20) unsigned NOT NULL,
  `marketplace_listing_id` bigint(20) unsigned NOT NULL,
  `opener_id` bigint(20) unsigned NOT NULL,
  `respondent_id` bigint(20) unsigned NOT NULL,
  `opener_role` varchar(10) NOT NULL,
  `reason` varchar(40) NOT NULL,
  `description` text NOT NULL,
  `amount_claimed` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'open',
  `resolution` varchar(30) DEFAULT NULL,
  `resolution_note` text DEFAULT NULL,
  `refund_amount` bigint(20) unsigned DEFAULT NULL,
  `seller_amount` bigint(20) unsigned DEFAULT NULL,
  `resolved_by` bigint(20) unsigned DEFAULT NULL,
  `resolved_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `pointbid_disputes_marketplace_listing_id_foreign` (`marketplace_listing_id`),
  KEY `pointbid_disputes_resolved_by_foreign` (`resolved_by`),
  KEY `pointbid_disputes_pointbid_private_transaction_id_status_index` (`pointbid_private_transaction_id`,`status`),
  KEY `pointbid_disputes_opener_id_status_index` (`opener_id`,`status`),
  KEY `pointbid_disputes_respondent_id_status_index` (`respondent_id`,`status`),
  KEY `pointbid_disputes_status_created_at_index` (`status`,`created_at`),
  CONSTRAINT `pointbid_disputes_marketplace_listing_id_foreign` FOREIGN KEY (`marketplace_listing_id`) REFERENCES `marketplace_listings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pointbid_disputes_opener_id_foreign` FOREIGN KEY (`opener_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pointbid_disputes_pointbid_private_transaction_id_foreign` FOREIGN KEY (`pointbid_private_transaction_id`) REFERENCES `pointbid_private_transactions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pointbid_disputes_resolved_by_foreign` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `pointbid_disputes_respondent_id_foreign` FOREIGN KEY (`respondent_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `pointbid_gamification_events`
--

DROP TABLE IF EXISTS `pointbid_gamification_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `pointbid_gamification_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `game_type` varchar(20) NOT NULL,
  `outcome` varchar(20) NOT NULL,
  `subject_type` varchar(60) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `points` int(11) NOT NULL DEFAULT 0,
  `streak` int(10) unsigned NOT NULL DEFAULT 0,
  `source_key` varchar(120) NOT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `pointbid_gamification_events_source_key_unique` (`source_key`),
  KEY `pointbid_gamification_events_user_id_created_at_index` (`user_id`,`created_at`),
  KEY `pointbid_gamification_events_subject_type_subject_id_index` (`subject_type`,`subject_id`),
  CONSTRAINT `pointbid_gamification_events_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `pointbid_gamification_stats`
--

DROP TABLE IF EXISTS `pointbid_gamification_stats`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `pointbid_gamification_stats` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `score` bigint(20) NOT NULL DEFAULT 0,
  `wins` int(10) unsigned NOT NULL DEFAULT 0,
  `losses` int(10) unsigned NOT NULL DEFAULT 0,
  `prediction_wins` int(10) unsigned NOT NULL DEFAULT 0,
  `prediction_losses` int(10) unsigned NOT NULL DEFAULT 0,
  `auction_wins` int(10) unsigned NOT NULL DEFAULT 0,
  `auction_losses` int(10) unsigned NOT NULL DEFAULT 0,
  `current_streak` int(10) unsigned NOT NULL DEFAULT 0,
  `best_streak` int(10) unsigned NOT NULL DEFAULT 0,
  `last_outcome` varchar(20) DEFAULT NULL,
  `last_played_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `pointbid_gamification_stats_user_id_unique` (`user_id`),
  KEY `pointbid_gamification_stats_score_wins_index` (`score`,`wins`),
  CONSTRAINT `pointbid_gamification_stats_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `pointbid_hidden_price_entries`
--

DROP TABLE IF EXISTS `pointbid_hidden_price_entries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `pointbid_hidden_price_entries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `pointbid_private_transaction_id` bigint(20) unsigned NOT NULL,
  `kind` varchar(20) NOT NULL DEFAULT 'recorded',
  `price_encrypted` text NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `recorded_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `pointbid_hidden_price_entries_recorded_by_foreign` (`recorded_by`),
  KEY `pointbid_ledger_transaction_index` (`pointbid_private_transaction_id`,`id`),
  CONSTRAINT `pointbid_hidden_price_entries_recorded_by_foreign` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `pointbid_ledger_transaction_foreign` FOREIGN KEY (`pointbid_private_transaction_id`) REFERENCES `pointbid_private_transactions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `pointbid_prediction_options`
--

DROP TABLE IF EXISTS `pointbid_prediction_options`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `pointbid_prediction_options` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `pointbid_prediction_id` bigint(20) unsigned NOT NULL,
  `label` varchar(80) NOT NULL,
  `min_value` bigint(20) unsigned DEFAULT NULL,
  `max_value` bigint(20) unsigned DEFAULT NULL,
  `outcome` varchar(20) DEFAULT NULL,
  `position` smallint(5) unsigned NOT NULL DEFAULT 0,
  `is_winning` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `pointbid_option_prediction_position_index` (`pointbid_prediction_id`,`position`),
  CONSTRAINT `pointbid_prediction_options_pointbid_prediction_id_foreign` FOREIGN KEY (`pointbid_prediction_id`) REFERENCES `pointbid_predictions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `pointbid_prediction_stakes`
--

DROP TABLE IF EXISTS `pointbid_prediction_stakes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `pointbid_prediction_stakes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `pointbid_prediction_id` bigint(20) unsigned NOT NULL,
  `pointbid_prediction_option_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `points` bigint(20) unsigned NOT NULL,
  `weight_bps` smallint(5) unsigned NOT NULL DEFAULT 10000,
  `effective_points` bigint(20) unsigned NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `payout_points` bigint(20) unsigned NOT NULL DEFAULT 0,
  `settled_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `pointbid_stake_prediction_user_unique` (`pointbid_prediction_id`,`user_id`),
  KEY `pointbid_stake_option_status_index` (`pointbid_prediction_option_id`,`status`),
  KEY `pointbid_stake_user_status_index` (`user_id`,`status`),
  CONSTRAINT `pointbid_prediction_stakes_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pointbid_stake_option_foreign` FOREIGN KEY (`pointbid_prediction_option_id`) REFERENCES `pointbid_prediction_options` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pointbid_stake_prediction_foreign` FOREIGN KEY (`pointbid_prediction_id`) REFERENCES `pointbid_predictions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `pointbid_predictions`
--

DROP TABLE IF EXISTS `pointbid_predictions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `pointbid_predictions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `marketplace_listing_id` bigint(20) unsigned NOT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `type` varchar(20) NOT NULL,
  `question` varchar(180) NOT NULL,
  `threshold` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'open',
  `closes_at` timestamp NULL DEFAULT NULL,
  `settled_at` timestamp NULL DEFAULT NULL,
  `hidden_price_encrypted` text DEFAULT NULL,
  `winning_option_id` bigint(20) unsigned DEFAULT NULL,
  `pool_points` bigint(20) unsigned NOT NULL DEFAULT 0,
  `fee_points` bigint(20) unsigned NOT NULL DEFAULT 0,
  `fee_bps` smallint(5) unsigned NOT NULL DEFAULT 500,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `pointbid_predictions_created_by_foreign` (`created_by`),
  KEY `pointbid_predictions_marketplace_listing_id_status_index` (`marketplace_listing_id`,`status`),
  KEY `pointbid_predictions_status_closes_at_index` (`status`,`closes_at`),
  CONSTRAINT `pointbid_predictions_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `pointbid_predictions_marketplace_listing_id_foreign` FOREIGN KEY (`marketplace_listing_id`) REFERENCES `marketplace_listings` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `pointbid_private_offers`
--

DROP TABLE IF EXISTS `pointbid_private_offers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `pointbid_private_offers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `marketplace_listing_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `amount_encrypted` text NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `message` varchar(500) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `selected_at` timestamp NULL DEFAULT NULL,
  `withdrawn_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `pointbid_private_offers_marketplace_listing_id_status_index` (`marketplace_listing_id`,`status`),
  KEY `pointbid_private_offers_user_id_created_at_index` (`user_id`,`created_at`),
  CONSTRAINT `pointbid_private_offers_marketplace_listing_id_foreign` FOREIGN KEY (`marketplace_listing_id`) REFERENCES `marketplace_listings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pointbid_private_offers_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `pointbid_private_transactions`
--

DROP TABLE IF EXISTS `pointbid_private_transactions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `pointbid_private_transactions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `marketplace_listing_id` bigint(20) unsigned NOT NULL,
  `pointbid_private_offer_id` bigint(20) unsigned DEFAULT NULL,
  `pointbid_auction_id` bigint(20) unsigned DEFAULT NULL,
  `seller_id` bigint(20) unsigned NOT NULL,
  `buyer_id` bigint(20) unsigned NOT NULL,
  `status` varchar(24) NOT NULL DEFAULT 'awaiting_confirmation',
  `final_price_encrypted` text DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `commission_bps` smallint(5) unsigned NOT NULL DEFAULT 500,
  `commission_encrypted` text DEFAULT NULL,
  `seller_confirmed_at` timestamp NULL DEFAULT NULL,
  `buyer_confirmed_at` timestamp NULL DEFAULT NULL,
  `confirmation_deadline` timestamp NULL DEFAULT NULL,
  `confirmed_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `cancel_reason` varchar(40) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `pointbid_private_transactions_pointbid_private_offer_id_foreign` (`pointbid_private_offer_id`),
  KEY `pointbid_tx_listing_status_index` (`marketplace_listing_id`,`status`),
  KEY `pointbid_tx_seller_status_index` (`seller_id`,`status`),
  KEY `pointbid_tx_buyer_status_index` (`buyer_id`,`status`),
  KEY `pointbid_tx_status_deadline_index` (`status`,`confirmation_deadline`),
  KEY `pointbid_private_transactions_pointbid_auction_id_status_index` (`pointbid_auction_id`,`status`),
  CONSTRAINT `pointbid_private_transactions_buyer_id_foreign` FOREIGN KEY (`buyer_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pointbid_private_transactions_marketplace_listing_id_foreign` FOREIGN KEY (`marketplace_listing_id`) REFERENCES `marketplace_listings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pointbid_private_transactions_pointbid_auction_id_foreign` FOREIGN KEY (`pointbid_auction_id`) REFERENCES `pointbid_auctions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `pointbid_private_transactions_pointbid_private_offer_id_foreign` FOREIGN KEY (`pointbid_private_offer_id`) REFERENCES `pointbid_private_offers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `pointbid_private_transactions_seller_id_foreign` FOREIGN KEY (`seller_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `pointbid_reviews`
--

DROP TABLE IF EXISTS `pointbid_reviews`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `pointbid_reviews` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `pointbid_private_transaction_id` bigint(20) unsigned NOT NULL,
  `marketplace_listing_id` bigint(20) unsigned NOT NULL,
  `reviewer_id` bigint(20) unsigned NOT NULL,
  `reviewee_id` bigint(20) unsigned NOT NULL,
  `reviewer_role` varchar(10) NOT NULL,
  `rating` tinyint(3) unsigned NOT NULL,
  `comment` text DEFAULT NULL,
  `visibility` varchar(12) NOT NULL DEFAULT 'published',
  `hidden_by` bigint(20) unsigned DEFAULT NULL,
  `hidden_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `pointbid_reviews_transaction_reviewer_unique` (`pointbid_private_transaction_id`,`reviewer_id`),
  KEY `pointbid_reviews_hidden_by_foreign` (`hidden_by`),
  KEY `pointbid_reviews_reviewee_id_visibility_index` (`reviewee_id`,`visibility`),
  KEY `pointbid_reviews_marketplace_listing_id_visibility_index` (`marketplace_listing_id`,`visibility`),
  KEY `pointbid_reviews_reviewer_id_visibility_index` (`reviewer_id`,`visibility`),
  CONSTRAINT `pointbid_reviews_hidden_by_foreign` FOREIGN KEY (`hidden_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `pointbid_reviews_marketplace_listing_id_foreign` FOREIGN KEY (`marketplace_listing_id`) REFERENCES `marketplace_listings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pointbid_reviews_pointbid_private_transaction_id_foreign` FOREIGN KEY (`pointbid_private_transaction_id`) REFERENCES `pointbid_private_transactions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pointbid_reviews_reviewee_id_foreign` FOREIGN KEY (`reviewee_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `pointbid_reviews_reviewer_id_foreign` FOREIGN KEY (`reviewer_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `pointbid_trust_scores`
--

DROP TABLE IF EXISTS `pointbid_trust_scores`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `pointbid_trust_scores` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `deals` int(10) unsigned NOT NULL DEFAULT 0,
  `rating_count` int(10) unsigned NOT NULL DEFAULT 0,
  `average_rating` decimal(3,2) NOT NULL DEFAULT 0.00,
  `positive_count` int(10) unsigned NOT NULL DEFAULT 0,
  `negative_count` int(10) unsigned NOT NULL DEFAULT 0,
  `open_disputes` int(10) unsigned NOT NULL DEFAULT 0,
  `lost_disputes` int(10) unsigned NOT NULL DEFAULT 0,
  `score` tinyint(3) unsigned NOT NULL DEFAULT 50,
  `recalculated_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `pointbid_trust_scores_user_id_unique` (`user_id`),
  KEY `pointbid_trust_scores_score_index` (`score`),
  CONSTRAINT `pointbid_trust_scores_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `portal_password_reset_tokens`
--

DROP TABLE IF EXISTS `portal_password_reset_tokens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `portal_password_reset_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `portal` varchar(20) NOT NULL,
  `token_hash` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `portal_password_reset_tokens_user_id_portal_unique` (`user_id`,`portal`),
  CONSTRAINT `portal_password_reset_tokens_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `price_list_items`
--

DROP TABLE IF EXISTS `price_list_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `price_list_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `price_list_id` bigint(20) unsigned NOT NULL,
  `item_id` bigint(20) unsigned DEFAULT NULL,
  `unit_amount` bigint(20) NOT NULL DEFAULT 0,
  `min_quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `price_list_items_pair_unique` (`price_list_id`,`item_id`,`min_quantity`),
  KEY `price_list_items_item_index` (`item_id`),
  CONSTRAINT `price_list_items_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `market_price_items` (`id`) ON DELETE SET NULL,
  CONSTRAINT `price_list_items_price_list_id_foreign` FOREIGN KEY (`price_list_id`) REFERENCES `price_lists` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `price_lists`
--

DROP TABLE IF EXISTS `price_lists`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `price_lists` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `name` varchar(120) NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `party_id` bigint(20) unsigned DEFAULT NULL,
  `starts_at` date DEFAULT NULL,
  `ends_at` date DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `price_lists_party_id_foreign` (`party_id`),
  KEY `price_lists_status_index` (`workspace_id`,`status`),
  KEY `price_lists_party_index` (`workspace_id`,`party_id`),
  CONSTRAINT `price_lists_party_id_foreign` FOREIGN KEY (`party_id`) REFERENCES `accounting_parties` (`id`) ON DELETE SET NULL,
  CONSTRAINT `price_lists_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `product_images`
--

DROP TABLE IF EXISTS `product_images`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `product_images` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint(20) unsigned NOT NULL,
  `url` varchar(500) NOT NULL,
  `alt` varchar(200) DEFAULT NULL,
  `position` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `product_images_product_id_position_index` (`product_id`,`position`),
  CONSTRAINT `product_images_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `product_option_groups`
--

DROP TABLE IF EXISTS `product_option_groups`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `product_option_groups` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint(20) unsigned NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `min_select` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `max_select` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `is_required` tinyint(1) NOT NULL DEFAULT 0,
  `position` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `product_option_groups_product_id_position_index` (`product_id`,`position`),
  CONSTRAINT `product_option_groups_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `product_options`
--

DROP TABLE IF EXISTS `product_options`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `product_options` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `product_option_group_id` bigint(20) unsigned NOT NULL,
  `name` varchar(120) NOT NULL,
  `price_delta` bigint(20) NOT NULL DEFAULT 0,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `position` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `product_options_product_option_group_id_position_index` (`product_option_group_id`,`position`),
  KEY `product_options_product_option_group_id_is_active_index` (`product_option_group_id`,`is_active`),
  CONSTRAINT `product_options_product_option_group_id_foreign` FOREIGN KEY (`product_option_group_id`) REFERENCES `product_option_groups` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `product_review_reports`
--

DROP TABLE IF EXISTS `product_review_reports`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `product_review_reports` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `product_review_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `reason` varchar(40) NOT NULL,
  `note` varchar(500) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `resolved_by` bigint(20) unsigned DEFAULT NULL,
  `resolved_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_review_reports_product_review_id_user_id_unique` (`product_review_id`,`user_id`),
  KEY `product_review_reports_user_id_foreign` (`user_id`),
  KEY `product_review_reports_resolved_by_foreign` (`resolved_by`),
  KEY `product_review_reports_status_id_index` (`status`,`id`),
  CONSTRAINT `product_review_reports_product_review_id_foreign` FOREIGN KEY (`product_review_id`) REFERENCES `product_reviews` (`id`) ON DELETE CASCADE,
  CONSTRAINT `product_review_reports_resolved_by_foreign` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `product_review_reports_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `product_review_votes`
--

DROP TABLE IF EXISTS `product_review_votes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `product_review_votes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `product_review_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_review_votes_product_review_id_user_id_unique` (`product_review_id`,`user_id`),
  KEY `product_review_votes_user_id_foreign` (`user_id`),
  CONSTRAINT `product_review_votes_product_review_id_foreign` FOREIGN KEY (`product_review_id`) REFERENCES `product_reviews` (`id`) ON DELETE CASCADE,
  CONSTRAINT `product_review_votes_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `product_reviews`
--

DROP TABLE IF EXISTS `product_reviews`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `product_reviews` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `rating` tinyint(3) unsigned NOT NULL,
  `comment` varchar(1000) DEFAULT NULL,
  `images` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`images`)),
  `status` varchar(20) NOT NULL DEFAULT 'approved',
  `verified_purchase` tinyint(1) NOT NULL DEFAULT 0,
  `moderated_at` timestamp NULL DEFAULT NULL,
  `moderated_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_reviews_product_id_user_id_unique` (`product_id`,`user_id`),
  KEY `product_reviews_user_id_foreign` (`user_id`),
  KEY `product_reviews_product_id_created_at_index` (`product_id`,`created_at`),
  KEY `product_reviews_moderated_by_foreign` (`moderated_by`),
  KEY `product_reviews_product_status_index` (`product_id`,`status`,`id`),
  CONSTRAINT `product_reviews_moderated_by_foreign` FOREIGN KEY (`moderated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `product_reviews_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `product_reviews_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `product_royalty_splits`
--

DROP TABLE IF EXISTS `product_royalty_splits`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `product_royalty_splits` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint(20) unsigned NOT NULL,
  `role` varchar(32) NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `publisher_id` bigint(20) unsigned DEFAULT NULL,
  `display_name` varchar(160) DEFAULT NULL,
  `share_bps` smallint(5) unsigned NOT NULL DEFAULT 0,
  `position` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `product_royalty_splits_user_id_foreign` (`user_id`),
  KEY `product_royalty_splits_publisher_id_foreign` (`publisher_id`),
  KEY `product_royalty_splits_product_id_position_index` (`product_id`,`position`),
  CONSTRAINT `product_royalty_splits_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `product_royalty_splits_publisher_id_foreign` FOREIGN KEY (`publisher_id`) REFERENCES `publishers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `product_royalty_splits_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `product_variants`
--

DROP TABLE IF EXISTS `product_variants`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `product_variants` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint(20) unsigned NOT NULL,
  `name` varchar(160) NOT NULL,
  `options` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`options`)),
  `sku` varchar(80) DEFAULT NULL,
  `price` bigint(20) DEFAULT NULL,
  `sale_price` bigint(20) DEFAULT NULL,
  `sale_ends_at` timestamp NULL DEFAULT NULL,
  `stock_quantity` int(11) NOT NULL DEFAULT 0,
  `image_url` varchar(500) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `position` int(11) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `product_variants_product_id_is_active_index` (`product_id`,`is_active`),
  KEY `product_variants_sku_index` (`sku`),
  CONSTRAINT `product_variants_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `product_views`
--

DROP TABLE IF EXISTS `product_views`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `product_views` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `viewed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_views_user_product_unique` (`user_id`,`product_id`),
  KEY `product_views_product_id_viewed_at_index` (`product_id`,`viewed_at`),
  CONSTRAINT `product_views_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `product_views_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `products`
--

DROP TABLE IF EXISTS `products`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `products` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `shop_category_id` bigint(20) unsigned DEFAULT NULL,
  `item_id` bigint(20) unsigned DEFAULT NULL,
  `name` varchar(160) NOT NULL,
  `slug` varchar(180) NOT NULL,
  `product_type` varchar(20) NOT NULL DEFAULT 'physical',
  `description` text DEFAULT NULL,
  `brand` varchar(120) DEFAULT NULL,
  `album_title` varchar(160) DEFAULT NULL,
  `track_number` smallint(5) unsigned DEFAULT NULL,
  `release_date` date DEFAULT NULL,
  `condition` varchar(20) NOT NULL DEFAULT 'new',
  `sku` varchar(80) DEFAULT NULL,
  `price` bigint(20) NOT NULL,
  `sale_price` bigint(20) DEFAULT NULL,
  `sale_ends_at` timestamp NULL DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `stock_quantity` int(11) NOT NULL DEFAULT 0,
  `track_stock` tinyint(1) NOT NULL DEFAULT 1,
  `preparation_minutes` smallint(5) unsigned DEFAULT NULL,
  `calories` int(10) unsigned DEFAULT NULL,
  `dietary_tags` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`dietary_tags`)),
  `weight_grams` int(10) unsigned DEFAULT NULL,
  `width_cm` int(10) unsigned DEFAULT NULL,
  `height_cm` int(10) unsigned DEFAULT NULL,
  `length_cm` int(10) unsigned DEFAULT NULL,
  `tags` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`tags`)),
  `variant_options` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`variant_options`)),
  `warranty_info` varchar(255) DEFAULT NULL,
  `return_policy` varchar(500) DEFAULT NULL,
  `image_url` varchar(500) DEFAULT NULL,
  `digital_path` varchar(500) DEFAULT NULL,
  `digital_file_name` varchar(255) DEFAULT NULL,
  `digital_mime` varchar(120) DEFAULT NULL,
  `digital_size` bigint(20) unsigned DEFAULT NULL,
  `duration_seconds` int(10) unsigned DEFAULT NULL,
  `preview_path` varchar(500) DEFAULT NULL,
  `preview_mime` varchar(100) DEFAULT NULL,
  `preview_size` bigint(20) unsigned DEFAULT NULL,
  `play_count` bigint(20) unsigned NOT NULL DEFAULT 0,
  `full_play_count` bigint(20) unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `submission_status` varchar(20) DEFAULT NULL,
  `submitted_at` timestamp NULL DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `reviewed_by` bigint(20) unsigned DEFAULT NULL,
  `review_note` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `vendor_id` bigint(20) unsigned DEFAULT NULL,
  `contributor_id` bigint(20) unsigned DEFAULT NULL,
  `publisher_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `products_slug_unique` (`slug`),
  UNIQUE KEY `products_sku_unique` (`sku`),
  KEY `products_shop_category_id_foreign` (`shop_category_id`),
  KEY `products_is_active_shop_category_id_index` (`is_active`,`shop_category_id`),
  KEY `products_vendor_id_is_active_index` (`vendor_id`,`is_active`),
  KEY `products_product_type_is_active_index` (`product_type`,`is_active`),
  KEY `products_featured_index` (`is_featured`,`is_active`),
  KEY `products_catalog_filter_index` (`is_active`,`vendor_id`,`shop_category_id`,`product_type`),
  KEY `products_brand_index` (`brand`),
  KEY `products_vendor_id_track_stock_index` (`vendor_id`,`track_stock`),
  KEY `products_product_type_is_active_play_count_index` (`product_type`,`is_active`,`play_count`),
  KEY `products_vendor_id_album_title_index` (`vendor_id`,`album_title`),
  KEY `products_publisher_id_foreign` (`publisher_id`),
  KEY `products_contributor_id_foreign` (`contributor_id`),
  KEY `products_reviewed_by_foreign` (`reviewed_by`),
  KEY `products_submission_status_index` (`submission_status`),
  KEY `products_item_id_index` (`item_id`),
  CONSTRAINT `products_contributor_id_foreign` FOREIGN KEY (`contributor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `products_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `market_price_items` (`id`) ON DELETE SET NULL,
  CONSTRAINT `products_publisher_id_foreign` FOREIGN KEY (`publisher_id`) REFERENCES `publishers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `products_reviewed_by_foreign` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `products_shop_category_id_foreign` FOREIGN KEY (`shop_category_id`) REFERENCES `shop_categories` (`id`) ON DELETE SET NULL,
  CONSTRAINT `products_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `promotions`
--

DROP TABLE IF EXISTS `promotions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `promotions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `business_id` bigint(20) unsigned DEFAULT NULL,
  `title` varchar(160) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `code` varchar(40) DEFAULT NULL,
  `discount_label` varchar(40) DEFAULT NULL,
  `image_url` varchar(500) DEFAULT NULL,
  `starts_at` timestamp NULL DEFAULT NULL,
  `ends_at` timestamp NULL DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `promotions_business_id_foreign` (`business_id`),
  KEY `promotions_is_active_starts_at_ends_at_index` (`is_active`,`starts_at`,`ends_at`),
  CONSTRAINT `promotions_business_id_foreign` FOREIGN KEY (`business_id`) REFERENCES `businesses` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `public_service_offices`
--

DROP TABLE IF EXISTS `public_service_offices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `public_service_offices` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(80) NOT NULL,
  `name` varchar(160) NOT NULL,
  `name_myanmar` varchar(255) DEFAULT NULL,
  `address` varchar(255) NOT NULL,
  `township` varchar(80) DEFAULT NULL,
  `city` varchar(60) NOT NULL,
  `phone` varchar(60) DEFAULT NULL,
  `opening_hours` varchar(120) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `public_service_offices_slug_unique` (`slug`),
  KEY `public_service_offices_city_index` (`city`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `public_services`
--

DROP TABLE IF EXISTS `public_services`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `public_services` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(100) NOT NULL,
  `name` varchar(160) NOT NULL,
  `name_myanmar` varchar(255) DEFAULT NULL,
  `category` varchar(40) NOT NULL,
  `summary` text NOT NULL,
  `description` text DEFAULT NULL,
  `fee` int(10) unsigned DEFAULT NULL,
  `fee_note` varchar(120) DEFAULT NULL,
  `processing_time` varchar(120) DEFAULT NULL,
  `required_documents` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`required_documents`)),
  `steps` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`steps`)),
  `office_id` bigint(20) unsigned DEFAULT NULL,
  `phone` varchar(60) DEFAULT NULL,
  `website` varchar(255) DEFAULT NULL,
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `public_services_slug_unique` (`slug`),
  KEY `public_services_office_id_foreign` (`office_id`),
  KEY `public_services_category_index` (`category`),
  KEY `public_services_is_active_is_featured_index` (`is_active`,`is_featured`),
  CONSTRAINT `public_services_office_id_foreign` FOREIGN KEY (`office_id`) REFERENCES `public_service_offices` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `publishers`
--

DROP TABLE IF EXISTS `publishers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `publishers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `name` varchar(160) NOT NULL,
  `slug` varchar(180) NOT NULL,
  `description` text DEFAULT NULL,
  `logo_url` varchar(500) DEFAULT NULL,
  `website` varchar(255) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `publishers_slug_unique` (`slug`),
  KEY `publishers_user_id_foreign` (`user_id`),
  KEY `publishers_created_by_foreign` (`created_by`),
  CONSTRAINT `publishers_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `publishers_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `red_packet_claims`
--

DROP TABLE IF EXISTS `red_packet_claims`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `red_packet_claims` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `red_packet_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `amount` bigint(20) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `red_packet_claims_red_packet_id_user_id_unique` (`red_packet_id`,`user_id`),
  KEY `red_packet_claims_user_id_id_index` (`user_id`,`id`),
  CONSTRAINT `red_packet_claims_red_packet_id_foreign` FOREIGN KEY (`red_packet_id`) REFERENCES `red_packets` (`id`) ON DELETE CASCADE,
  CONSTRAINT `red_packet_claims_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `red_packets`
--

DROP TABLE IF EXISTS `red_packets`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `red_packets` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(32) NOT NULL,
  `share_code` varchar(12) DEFAULT NULL,
  `sender_id` bigint(20) unsigned NOT NULL,
  `conversation_id` bigint(20) unsigned DEFAULT NULL,
  `message_id` bigint(20) unsigned DEFAULT NULL,
  `type` varchar(16) NOT NULL DEFAULT 'lucky',
  `total_amount` bigint(20) NOT NULL,
  `total_count` int(10) unsigned NOT NULL,
  `remaining_amount` bigint(20) NOT NULL,
  `remaining_count` int(10) unsigned NOT NULL,
  `greeting` varchar(50) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `expires_at` timestamp NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `red_packets_number_unique` (`number`),
  UNIQUE KEY `red_packets_share_code_unique` (`share_code`),
  KEY `red_packets_message_id_foreign` (`message_id`),
  KEY `red_packets_conversation_id_status_index` (`conversation_id`,`status`),
  KEY `red_packets_sender_id_id_index` (`sender_id`,`id`),
  CONSTRAINT `red_packets_conversation_id_foreign` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `red_packets_message_id_foreign` FOREIGN KEY (`message_id`) REFERENCES `messages` (`id`) ON DELETE SET NULL,
  CONSTRAINT `red_packets_sender_id_foreign` FOREIGN KEY (`sender_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `reports`
--

DROP TABLE IF EXISTS `reports`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `reports` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `reporter_id` bigint(20) unsigned NOT NULL,
  `reportable_type` varchar(255) NOT NULL,
  `reportable_id` bigint(20) unsigned NOT NULL,
  `category` varchar(40) NOT NULL,
  `description` text DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'open',
  `reviewed_by` bigint(20) unsigned DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `resolution_note` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `reports_reportable_type_reportable_id_index` (`reportable_type`,`reportable_id`),
  KEY `reports_reviewed_by_foreign` (`reviewed_by`),
  KEY `reports_status_created_at_index` (`status`,`created_at`),
  KEY `reports_reporter_id_created_at_index` (`reporter_id`,`created_at`),
  CONSTRAINT `reports_reporter_id_foreign` FOREIGN KEY (`reporter_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `reports_reviewed_by_foreign` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `saved_jobs`
--

DROP TABLE IF EXISTS `saved_jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `saved_jobs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `job_posting_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `saved_jobs_user_id_job_posting_id_unique` (`user_id`,`job_posting_id`),
  KEY `saved_jobs_job_posting_id_created_at_index` (`job_posting_id`,`created_at`),
  CONSTRAINT `saved_jobs_job_posting_id_foreign` FOREIGN KEY (`job_posting_id`) REFERENCES `job_postings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `saved_jobs_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `savings_accounts`
--

DROP TABLE IF EXISTS `savings_accounts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `savings_accounts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(30) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `savings_plan_id` bigint(20) unsigned NOT NULL,
  `name` varchar(120) DEFAULT NULL,
  `status` varchar(12) NOT NULL DEFAULT 'active',
  `principal` bigint(20) NOT NULL DEFAULT 0,
  `interest_accrued` bigint(20) NOT NULL DEFAULT 0,
  `interest_paid` bigint(20) NOT NULL DEFAULT 0,
  `total_deposited` bigint(20) NOT NULL DEFAULT 0,
  `interest_remainder` bigint(20) unsigned NOT NULL DEFAULT 0,
  `interest_basis` varchar(10) NOT NULL,
  `interest_bps` int(10) unsigned NOT NULL,
  `term_days` smallint(5) unsigned NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'ATT',
  `opened_at` timestamp NOT NULL,
  `maturity_at` timestamp NULL DEFAULT NULL,
  `last_accrued_at` timestamp NULL DEFAULT NULL,
  `closed_at` timestamp NULL DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `savings_accounts_number_unique` (`number`),
  KEY `savings_accounts_savings_plan_id_foreign` (`savings_plan_id`),
  KEY `savings_accounts_user_id_status_index` (`user_id`,`status`),
  KEY `savings_accounts_status_maturity_at_index` (`status`,`maturity_at`),
  CONSTRAINT `savings_accounts_savings_plan_id_foreign` FOREIGN KEY (`savings_plan_id`) REFERENCES `savings_plans` (`id`),
  CONSTRAINT `savings_accounts_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `savings_plans`
--

DROP TABLE IF EXISTS `savings_plans`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `savings_plans` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(40) NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `type` varchar(10) NOT NULL,
  `term_days` smallint(5) unsigned NOT NULL DEFAULT 0,
  `interest_bps` int(10) unsigned NOT NULL DEFAULT 0,
  `interest_basis` varchar(10) NOT NULL DEFAULT 'term',
  `min_amount` bigint(20) NOT NULL DEFAULT 1000,
  `max_amount` bigint(20) DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'ATT',
  `allow_early_withdrawal` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `savings_plans_code_unique` (`code`),
  KEY `savings_plans_is_active_sort_order_index` (`is_active`,`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `savings_transactions`
--

DROP TABLE IF EXISTS `savings_transactions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `savings_transactions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `savings_account_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `type` varchar(12) NOT NULL,
  `amount` bigint(20) NOT NULL,
  `balance_after` bigint(20) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `savings_transactions_savings_account_id_id_index` (`savings_account_id`,`id`),
  KEY `savings_transactions_user_id_created_at_index` (`user_id`,`created_at`),
  CONSTRAINT `savings_transactions_savings_account_id_foreign` FOREIGN KEY (`savings_account_id`) REFERENCES `savings_accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `savings_transactions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `scheduled_tasks`
--

DROP TABLE IF EXISTS `scheduled_tasks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `scheduled_tasks` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `app` varchar(40) DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `frequency` varchar(20) NOT NULL DEFAULT 'daily',
  `cron_expression` varchar(40) DEFAULT NULL,
  `command` varchar(160) DEFAULT NULL,
  `payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`payload`)),
  `timezone` varchar(64) DEFAULT NULL,
  `next_run_at` timestamp NULL DEFAULT NULL,
  `last_run_at` timestamp NULL DEFAULT NULL,
  `last_status` varchar(20) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `scheduled_tasks_due_index` (`workspace_id`,`is_active`,`next_run_at`),
  CONSTRAINT `scheduled_tasks_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `sessions`
--

DROP TABLE IF EXISTS `sessions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `sessions` (
  `id` varchar(255) NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `payload` longtext NOT NULL,
  `last_activity` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `sessions_user_id_index` (`user_id`),
  KEY `sessions_last_activity_index` (`last_activity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `settings`
--

DROP TABLE IF EXISTS `settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `settings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `group` varchar(64) NOT NULL,
  `key` varchar(191) NOT NULL,
  `value` longtext DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `settings_key_unique` (`key`),
  KEY `settings_group_index` (`group`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `shop_categories`
--

DROP TABLE IF EXISTS `shop_categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `shop_categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `vendor_id` bigint(20) unsigned DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `slug` varchar(140) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `position` int(11) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `shop_categories_slug_unique` (`slug`),
  KEY `shop_categories_vendor_id_position_index` (`vendor_id`,`position`),
  CONSTRAINT `shop_categories_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `shop_follows`
--

DROP TABLE IF EXISTS `shop_follows`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `shop_follows` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `vendor_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `shop_follows_user_id_vendor_id_unique` (`user_id`,`vendor_id`),
  KEY `shop_follows_vendor_id_index` (`vendor_id`),
  CONSTRAINT `shop_follows_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `shop_follows_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `shop_return_events`
--

DROP TABLE IF EXISTS `shop_return_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `shop_return_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `shop_return_request_id` bigint(20) unsigned NOT NULL,
  `status` varchar(40) NOT NULL,
  `note` varchar(500) DEFAULT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `shop_return_events_actor_id_foreign` (`actor_id`),
  KEY `shop_return_events_shop_return_request_id_id_index` (`shop_return_request_id`,`id`),
  CONSTRAINT `shop_return_events_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `shop_return_events_shop_return_request_id_foreign` FOREIGN KEY (`shop_return_request_id`) REFERENCES `shop_return_requests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `shop_return_items`
--

DROP TABLE IF EXISTS `shop_return_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `shop_return_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `shop_return_request_id` bigint(20) unsigned NOT NULL,
  `order_item_id` bigint(20) unsigned NOT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `refund_amount` bigint(20) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `shop_return_items_shop_return_request_id_order_item_id_unique` (`shop_return_request_id`,`order_item_id`),
  KEY `shop_return_items_order_item_id_id_index` (`order_item_id`,`id`),
  CONSTRAINT `shop_return_items_order_item_id_foreign` FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`) ON DELETE CASCADE,
  CONSTRAINT `shop_return_items_shop_return_request_id_foreign` FOREIGN KEY (`shop_return_request_id`) REFERENCES `shop_return_requests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `shop_return_requests`
--

DROP TABLE IF EXISTS `shop_return_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `shop_return_requests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(40) NOT NULL,
  `order_id` bigint(20) unsigned NOT NULL,
  `vendor_order_id` bigint(20) unsigned DEFAULT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `vendor_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'requested',
  `reason` varchar(40) NOT NULL,
  `description` varchar(1000) DEFAULT NULL,
  `evidence` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`evidence`)),
  `refund_amount` bigint(20) NOT NULL DEFAULT 0,
  `refund_status` varchar(20) NOT NULL DEFAULT 'pending',
  `tracking_number` varchar(120) DEFAULT NULL,
  `vendor_note` varchar(500) DEFAULT NULL,
  `admin_note` varchar(500) DEFAULT NULL,
  `requested_at` timestamp NULL DEFAULT NULL,
  `approved_at` timestamp NULL DEFAULT NULL,
  `rejected_at` timestamp NULL DEFAULT NULL,
  `shipped_at` timestamp NULL DEFAULT NULL,
  `received_at` timestamp NULL DEFAULT NULL,
  `refunded_at` timestamp NULL DEFAULT NULL,
  `closed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `shop_return_requests_number_unique` (`number`),
  KEY `shop_return_requests_order_id_foreign` (`order_id`),
  KEY `shop_return_requests_user_id_status_index` (`user_id`,`status`),
  KEY `shop_return_requests_vendor_id_status_index` (`vendor_id`,`status`),
  KEY `shop_return_requests_vendor_order_id_status_index` (`vendor_order_id`,`status`),
  CONSTRAINT `shop_return_requests_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `shop_return_requests_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `shop_return_requests_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE SET NULL,
  CONSTRAINT `shop_return_requests_vendor_order_id_foreign` FOREIGN KEY (`vendor_order_id`) REFERENCES `vendor_orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `short_comments`
--

DROP TABLE IF EXISTS `short_comments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `short_comments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `short_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `body` text NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `short_comments_thread_index` (`short_id`,`id`),
  KEY `short_comments_member_index` (`user_id`,`created_at`),
  CONSTRAINT `short_comments_short_id_foreign` FOREIGN KEY (`short_id`) REFERENCES `shorts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `short_comments_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `short_follows`
--

DROP TABLE IF EXISTS `short_follows`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `short_follows` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `follower_id` bigint(20) unsigned NOT NULL,
  `followed_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `short_follows_unique` (`follower_id`,`followed_id`),
  KEY `short_follows_creator_index` (`followed_id`,`id`),
  CONSTRAINT `short_follows_followed_id_foreign` FOREIGN KEY (`followed_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `short_follows_follower_id_foreign` FOREIGN KEY (`follower_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `short_likes`
--

DROP TABLE IF EXISTS `short_likes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `short_likes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `short_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `short_likes_unique` (`short_id`,`user_id`),
  KEY `short_likes_member_index` (`user_id`,`short_id`),
  CONSTRAINT `short_likes_short_id_foreign` FOREIGN KEY (`short_id`) REFERENCES `shorts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `short_likes_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `short_play_bonuses`
--

DROP TABLE IF EXISTS `short_play_bonuses`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `short_play_bonuses` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `short_id` bigint(20) unsigned DEFAULT NULL,
  `view_event_id` bigint(20) unsigned NOT NULL,
  `viewer_id` bigint(20) unsigned DEFAULT NULL,
  `bonus_day` date DEFAULT NULL,
  `amount` bigint(20) NOT NULL,
  `currency` varchar(3) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `paid_at` timestamp NULL DEFAULT NULL,
  `wallet_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `short_play_bonuses_view_event_id_unique` (`view_event_id`),
  UNIQUE KEY `short_play_bonuses_dedupe_unique` (`short_id`,`viewer_id`,`bonus_day`),
  KEY `short_play_bonuses_viewer_id_foreign` (`viewer_id`),
  KEY `short_play_bonuses_wallet_transaction_id_foreign` (`wallet_transaction_id`),
  KEY `short_play_bonuses_creator_index` (`user_id`,`created_at`),
  KEY `short_play_bonuses_backlog_index` (`status`,`id`),
  CONSTRAINT `short_play_bonuses_short_id_foreign` FOREIGN KEY (`short_id`) REFERENCES `shorts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `short_play_bonuses_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `short_play_bonuses_view_event_id_foreign` FOREIGN KEY (`view_event_id`) REFERENCES `short_view_events` (`id`) ON DELETE CASCADE,
  CONSTRAINT `short_play_bonuses_viewer_id_foreign` FOREIGN KEY (`viewer_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `short_play_bonuses_wallet_transaction_id_foreign` FOREIGN KEY (`wallet_transaction_id`) REFERENCES `wallet_transactions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `short_tips`
--

DROP TABLE IF EXISTS `short_tips`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `short_tips` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `short_id` bigint(20) unsigned DEFAULT NULL,
  `creator_id` bigint(20) unsigned NOT NULL,
  `fan_id` bigint(20) unsigned NOT NULL,
  `amount` bigint(20) NOT NULL,
  `fee` bigint(20) NOT NULL DEFAULT 0,
  `net_amount` bigint(20) NOT NULL,
  `currency` varchar(3) NOT NULL,
  `message` varchar(255) DEFAULT NULL,
  `anonymous` tinyint(1) NOT NULL DEFAULT 0,
  `out_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `in_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `short_tips_out_transaction_id_foreign` (`out_transaction_id`),
  KEY `short_tips_in_transaction_id_foreign` (`in_transaction_id`),
  KEY `short_tips_creator_index` (`creator_id`,`created_at`),
  KEY `short_tips_clip_index` (`short_id`,`created_at`),
  KEY `short_tips_fan_index` (`fan_id`,`created_at`),
  CONSTRAINT `short_tips_creator_id_foreign` FOREIGN KEY (`creator_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `short_tips_fan_id_foreign` FOREIGN KEY (`fan_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `short_tips_in_transaction_id_foreign` FOREIGN KEY (`in_transaction_id`) REFERENCES `wallet_transactions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `short_tips_out_transaction_id_foreign` FOREIGN KEY (`out_transaction_id`) REFERENCES `wallet_transactions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `short_tips_short_id_foreign` FOREIGN KEY (`short_id`) REFERENCES `shorts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `short_view_events`
--

DROP TABLE IF EXISTS `short_view_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `short_view_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `short_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `ip_hash` varchar(64) DEFAULT NULL,
  `completed` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `short_view_events_user_id_foreign` (`user_id`),
  KEY `short_view_events_time_index` (`short_id`,`created_at`),
  KEY `short_view_events_dedupe_index` (`short_id`,`user_id`,`created_at`),
  CONSTRAINT `short_view_events_short_id_foreign` FOREIGN KEY (`short_id`) REFERENCES `shorts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `short_view_events_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `shorts`
--

DROP TABLE IF EXISTS `shorts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `shorts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `caption` varchar(500) DEFAULT NULL,
  `topic` varchar(60) DEFAULT NULL,
  `tags` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`tags`)),
  `video_path` varchar(500) NOT NULL,
  `video_mime` varchar(120) DEFAULT NULL,
  `video_size` bigint(20) unsigned DEFAULT NULL,
  `duration_seconds` smallint(5) unsigned DEFAULT NULL,
  `width` int(10) unsigned DEFAULT NULL,
  `height` int(10) unsigned DEFAULT NULL,
  `poster_path` varchar(500) DEFAULT NULL,
  `visibility` varchar(20) NOT NULL DEFAULT 'public',
  `allow_comments` tinyint(1) NOT NULL DEFAULT 1,
  `views_count` bigint(20) unsigned NOT NULL DEFAULT 0,
  `likes_count` bigint(20) unsigned NOT NULL DEFAULT 0,
  `comments_count` bigint(20) unsigned NOT NULL DEFAULT 0,
  `shares_count` bigint(20) unsigned NOT NULL DEFAULT 0,
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `hidden_at` timestamp NULL DEFAULT NULL,
  `hidden_reason` varchar(200) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `shorts_feed_index` (`visibility`,`id`),
  KEY `shorts_creator_index` (`user_id`,`id`),
  KEY `shorts_topic_index` (`topic`,`visibility`,`id`),
  KEY `shorts_featured_index` (`is_featured`,`id`),
  KEY `shorts_hidden_index` (`hidden_at`),
  CONSTRAINT `shorts_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `sim_actions`
--

DROP TABLE IF EXISTS `sim_actions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `sim_actions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `citizen_id` bigint(20) unsigned NOT NULL,
  `run_id` bigint(20) unsigned DEFAULT NULL,
  `category` varchar(24) NOT NULL,
  `action_key` varchar(64) NOT NULL,
  `module` varchar(40) DEFAULT NULL,
  `outcome` varchar(12) NOT NULL DEFAULT 'acted',
  `title` varchar(160) NOT NULL,
  `narrative` text DEFAULT NULL,
  `amount` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(8) NOT NULL DEFAULT 'ATT',
  `entity_type` varchar(80) DEFAULT NULL,
  `entity_id` bigint(20) unsigned DEFAULT NULL,
  `counterparty_user_id` bigint(20) unsigned DEFAULT NULL,
  `score` decimal(8,3) DEFAULT NULL,
  `duration_minutes` int(10) unsigned NOT NULL DEFAULT 0,
  `needs` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`needs`)),
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `error` varchar(300) DEFAULT NULL,
  `sim_at` timestamp NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `sim_actions_counterparty_user_id_foreign` (`counterparty_user_id`),
  KEY `sim_actions_citizen_id_sim_at_index` (`citizen_id`,`sim_at`),
  KEY `sim_actions_category_sim_at_index` (`category`,`sim_at`),
  KEY `sim_actions_outcome_sim_at_index` (`outcome`,`sim_at`),
  KEY `sim_actions_module_sim_at_index` (`module`,`sim_at`),
  KEY `sim_actions_entity_type_entity_id_index` (`entity_type`,`entity_id`),
  KEY `sim_actions_run_id_outcome_index` (`run_id`,`outcome`),
  CONSTRAINT `sim_actions_citizen_id_foreign` FOREIGN KEY (`citizen_id`) REFERENCES `sim_citizens` (`id`) ON DELETE CASCADE,
  CONSTRAINT `sim_actions_counterparty_user_id_foreign` FOREIGN KEY (`counterparty_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `sim_actions_run_id_foreign` FOREIGN KEY (`run_id`) REFERENCES `sim_runs` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `sim_citizens`
--

DROP TABLE IF EXISTS `sim_citizens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `sim_citizens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `seed` int(10) unsigned NOT NULL,
  `persona` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`persona`)),
  `needs` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`needs`)),
  `routine` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`routine`)),
  `assets` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`assets`)),
  `stats` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`stats`)),
  `last_act_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `sim_citizens_user_id_unique` (`user_id`),
  KEY `sim_citizens_status_last_act_at_index` (`status`,`last_act_at`),
  CONSTRAINT `sim_citizens_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `sim_employments`
--

DROP TABLE IF EXISTS `sim_employments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `sim_employments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `employer_citizen_id` bigint(20) unsigned NOT NULL,
  `citizen_id` bigint(20) unsigned NOT NULL,
  `job_title` varchar(80) NOT NULL,
  `profession` varchar(60) DEFAULT NULL,
  `salary` bigint(20) unsigned NOT NULL,
  `currency` varchar(8) NOT NULL DEFAULT 'ATT',
  `pay_cycle` varchar(12) NOT NULL DEFAULT 'monthly',
  `work_days` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`work_days`)),
  `shift_start` varchar(5) NOT NULL DEFAULT '09:00',
  `shift_end` varchar(5) NOT NULL DEFAULT '18:00',
  `work_burn` tinyint(3) unsigned NOT NULL DEFAULT 26,
  `last_paid_at` timestamp NULL DEFAULT NULL,
  `started_at` timestamp NOT NULL,
  `ended_at` timestamp NULL DEFAULT NULL,
  `status` varchar(12) NOT NULL DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `sim_employments_citizen_id_status_index` (`citizen_id`,`status`),
  KEY `sim_employments_employer_citizen_id_status_index` (`employer_citizen_id`,`status`),
  CONSTRAINT `sim_employments_citizen_id_foreign` FOREIGN KEY (`citizen_id`) REFERENCES `sim_citizens` (`id`) ON DELETE CASCADE,
  CONSTRAINT `sim_employments_employer_citizen_id_foreign` FOREIGN KEY (`employer_citizen_id`) REFERENCES `sim_citizens` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `sim_runs`
--

DROP TABLE IF EXISTS `sim_runs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `sim_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `mode` varchar(12) NOT NULL,
  `started_at` timestamp NOT NULL,
  `finished_at` timestamp NULL DEFAULT NULL,
  `sim_from` timestamp NULL DEFAULT NULL,
  `sim_to` timestamp NULL DEFAULT NULL,
  `ticks` int(10) unsigned NOT NULL DEFAULT 0,
  `citizens` int(10) unsigned NOT NULL DEFAULT 0,
  `acted` int(10) unsigned NOT NULL DEFAULT 0,
  `skipped` int(10) unsigned NOT NULL DEFAULT 0,
  `failed` int(10) unsigned NOT NULL DEFAULT 0,
  `earned` bigint(20) unsigned NOT NULL DEFAULT 0,
  `spent` bigint(20) unsigned NOT NULL DEFAULT 0,
  `stats` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`stats`)),
  `note` varchar(190) DEFAULT NULL,
  `error` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `sim_runs_mode_started_at_index` (`mode`,`started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `sim_worlds`
--

DROP TABLE IF EXISTS `sim_worlds`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `sim_worlds` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `country_code` varchar(2) NOT NULL DEFAULT 'MM',
  `clock_at` timestamp NOT NULL,
  `day_number` int(10) unsigned NOT NULL DEFAULT 1,
  `last_tick_at` timestamp NULL DEFAULT NULL,
  `ticks_run` bigint(20) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `sim_worlds_country_code_unique` (`country_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_access_policies`
--

DROP TABLE IF EXISTS `suite_access_policies`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_access_policies` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `app` varchar(40) DEFAULT NULL,
  `subject_type` varchar(40) DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `effect` varchar(10) NOT NULL DEFAULT 'deny',
  `conditions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`conditions`)),
  `priority` int(10) unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `suite_access_policies_lookup_index` (`workspace_id`,`is_active`,`priority`),
  CONSTRAINT `suite_access_policies_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_attachments`
--

DROP TABLE IF EXISTS `suite_attachments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_attachments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `subject_type` varchar(40) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `disk` varchar(40) NOT NULL DEFAULT 'local',
  `path` varchar(500) NOT NULL,
  `name` varchar(180) NOT NULL,
  `kind` varchar(20) NOT NULL DEFAULT 'document',
  `mime` varchar(120) DEFAULT NULL,
  `size` bigint(20) unsigned NOT NULL DEFAULT 0,
  `uploaded_by_member_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `suite_attachments_uploaded_by_member_id_foreign` (`uploaded_by_member_id`),
  KEY `suite_attachments_subject_index` (`workspace_id`,`subject_type`,`subject_id`),
  KEY `suite_attachments_subject_ref_index` (`subject_type`,`subject_id`),
  CONSTRAINT `suite_attachments_uploaded_by_member_id_foreign` FOREIGN KEY (`uploaded_by_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `suite_attachments_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_automation_runs`
--

DROP TABLE IF EXISTS `suite_automation_runs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_automation_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `automation_id` bigint(20) unsigned NOT NULL,
  `subject_type` varchar(40) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `outcome` varchar(20) NOT NULL,
  `detail` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `suite_automation_runs_automation_id_foreign` (`automation_id`),
  KEY `suite_automation_runs_rule_index` (`workspace_id`,`automation_id`),
  KEY `suite_automation_runs_subject_index` (`subject_type`,`subject_id`),
  CONSTRAINT `suite_automation_runs_automation_id_foreign` FOREIGN KEY (`automation_id`) REFERENCES `suite_automations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `suite_automation_runs_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_automations`
--

DROP TABLE IF EXISTS `suite_automations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_automations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `app` varchar(40) NOT NULL,
  `subject_type` varchar(40) NOT NULL,
  `name` varchar(80) NOT NULL,
  `trigger` varchar(40) NOT NULL,
  `conditions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`conditions`)),
  `actions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`actions`)),
  `once_per_record` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `position` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `last_run_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_automations_name_unique` (`workspace_id`,`subject_type`,`name`),
  KEY `suite_automations_trigger_index` (`subject_type`,`trigger`,`is_active`),
  CONSTRAINT `suite_automations_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_billing_invoice_items`
--

DROP TABLE IF EXISTS `suite_billing_invoice_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_billing_invoice_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `billing_invoice_id` bigint(20) unsigned NOT NULL,
  `description` varchar(200) NOT NULL,
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `unit_price` bigint(20) NOT NULL DEFAULT 0,
  `amount` bigint(20) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `suite_billing_invoice_items_invoice_index` (`billing_invoice_id`),
  CONSTRAINT `suite_billing_invoice_items_billing_invoice_id_foreign` FOREIGN KEY (`billing_invoice_id`) REFERENCES `suite_billing_invoices` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_billing_invoices`
--

DROP TABLE IF EXISTS `suite_billing_invoices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_billing_invoices` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(40) NOT NULL,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `subscription_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `period_start` date DEFAULT NULL,
  `period_end` date DEFAULT NULL,
  `issue_date` date NOT NULL,
  `due_date` date DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `subtotal` bigint(20) NOT NULL DEFAULT 0,
  `tax_total` bigint(20) NOT NULL DEFAULT 0,
  `total` bigint(20) NOT NULL DEFAULT 0,
  `amount_paid` bigint(20) NOT NULL DEFAULT 0,
  `paid_at` timestamp NULL DEFAULT NULL,
  `payment_id` bigint(20) unsigned DEFAULT NULL,
  `voided_at` timestamp NULL DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_billing_invoices_number_unique` (`number`),
  KEY `suite_billing_invoices_subscription_id_foreign` (`subscription_id`),
  KEY `suite_billing_invoices_payment_id_foreign` (`payment_id`),
  KEY `suite_billing_invoices_status_index` (`workspace_id`,`status`),
  KEY `suite_billing_invoices_due_index` (`status`,`due_date`),
  CONSTRAINT `suite_billing_invoices_payment_id_foreign` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `suite_billing_invoices_subscription_id_foreign` FOREIGN KEY (`subscription_id`) REFERENCES `suite_subscriptions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `suite_billing_invoices_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_custom_fields`
--

DROP TABLE IF EXISTS `suite_custom_fields`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_custom_fields` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `app` varchar(40) NOT NULL,
  `subject_type` varchar(40) NOT NULL,
  `key` varchar(60) NOT NULL,
  `label` varchar(120) NOT NULL,
  `type` varchar(20) NOT NULL DEFAULT 'text',
  `options` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`options`)),
  `is_required` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `position` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_custom_fields_key_unique` (`workspace_id`,`subject_type`,`key`),
  KEY `suite_custom_fields_lookup_index` (`workspace_id`,`subject_type`,`is_active`),
  CONSTRAINT `suite_custom_fields_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_custom_values`
--

DROP TABLE IF EXISTS `suite_custom_values`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_custom_values` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `custom_field_id` bigint(20) unsigned NOT NULL,
  `subject_type` varchar(40) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `value` varchar(2000) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_custom_values_row_unique` (`custom_field_id`,`subject_type`,`subject_id`),
  KEY `suite_custom_values_subject_index` (`workspace_id`,`subject_type`,`subject_id`),
  CONSTRAINT `suite_custom_values_custom_field_id_foreign` FOREIGN KEY (`custom_field_id`) REFERENCES `suite_custom_fields` (`id`) ON DELETE CASCADE,
  CONSTRAINT `suite_custom_values_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_field_permissions`
--

DROP TABLE IF EXISTS `suite_field_permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_field_permissions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `app` varchar(40) NOT NULL,
  `subject_type` varchar(40) NOT NULL,
  `field` varchar(60) NOT NULL,
  `rule` varchar(10) NOT NULL DEFAULT 'hidden',
  `min_role` varchar(20) NOT NULL DEFAULT 'manager',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_field_permissions_pair_unique` (`workspace_id`,`app`,`subject_type`,`field`),
  CONSTRAINT `suite_field_permissions_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_members`
--

DROP TABLE IF EXISTS `suite_members`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_members` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `role` varchar(20) NOT NULL DEFAULT 'viewer',
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `job_title` varchar(120) DEFAULT NULL,
  `app_roles` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`app_roles`)),
  `invited_by` bigint(20) unsigned DEFAULT NULL,
  `joined_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `branch_id` bigint(20) unsigned DEFAULT NULL,
  `department_id` bigint(20) unsigned DEFAULT NULL,
  `employee_code` varchar(40) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_members_workspace_id_user_id_unique` (`workspace_id`,`user_id`),
  KEY `suite_members_invited_by_foreign` (`invited_by`),
  KEY `suite_members_user_id_status_index` (`user_id`,`status`),
  KEY `suite_members_workspace_id_role_index` (`workspace_id`,`role`),
  KEY `suite_members_branch_id_foreign` (`branch_id`),
  KEY `suite_members_department_id_foreign` (`department_id`),
  KEY `suite_members_branch_index` (`workspace_id`,`branch_id`),
  KEY `suite_members_department_index` (`workspace_id`,`department_id`),
  CONSTRAINT `suite_members_branch_id_foreign` FOREIGN KEY (`branch_id`) REFERENCES `organization_branches` (`id`) ON DELETE SET NULL,
  CONSTRAINT `suite_members_department_id_foreign` FOREIGN KEY (`department_id`) REFERENCES `organization_departments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `suite_members_invited_by_foreign` FOREIGN KEY (`invited_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `suite_members_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `suite_members_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_module_permissions`
--

DROP TABLE IF EXISTS `suite_module_permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_module_permissions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `app` varchar(40) NOT NULL,
  `subject_type` varchar(40) NOT NULL,
  `action` varchar(30) NOT NULL,
  `min_role` varchar(20) NOT NULL DEFAULT 'viewer',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_module_permissions_pair_unique` (`workspace_id`,`app`,`subject_type`,`action`),
  CONSTRAINT `suite_module_permissions_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_permissions`
--

DROP TABLE IF EXISTS `suite_permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_permissions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `app` varchar(40) NOT NULL,
  `key` varchar(80) NOT NULL,
  `label` varchar(120) NOT NULL,
  `description` varchar(300) DEFAULT NULL,
  `is_system` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_permissions_key_unique` (`app`,`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_plan_features`
--

DROP TABLE IF EXISTS `suite_plan_features`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_plan_features` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `plan_id` bigint(20) unsigned NOT NULL,
  `app` varchar(40) NOT NULL,
  `key` varchar(60) NOT NULL,
  `value` varchar(120) DEFAULT NULL,
  `value_numeric` bigint(20) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_plan_features_pair_unique` (`plan_id`,`app`,`key`),
  CONSTRAINT `suite_plan_features_plan_id_foreign` FOREIGN KEY (`plan_id`) REFERENCES `suite_plans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_plans`
--

DROP TABLE IF EXISTS `suite_plans`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_plans` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `slug` varchar(140) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `price` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `billing_period` varchar(20) NOT NULL DEFAULT 'monthly',
  `seat_limit` int(10) unsigned DEFAULT NULL,
  `is_public` tinyint(1) NOT NULL DEFAULT 1,
  `position` int(10) unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_plans_slug_unique` (`slug`),
  KEY `suite_plans_active_index` (`is_active`,`position`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_role_permissions`
--

DROP TABLE IF EXISTS `suite_role_permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_role_permissions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `app` varchar(40) NOT NULL,
  `role` varchar(20) NOT NULL,
  `permission_id` bigint(20) unsigned NOT NULL,
  `granted_by_member_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_role_permissions_pair_unique` (`workspace_id`,`app`,`role`,`permission_id`),
  KEY `suite_role_permissions_granted_by_member_id_foreign` (`granted_by_member_id`),
  KEY `suite_role_permissions_permission_index` (`permission_id`),
  CONSTRAINT `suite_role_permissions_granted_by_member_id_foreign` FOREIGN KEY (`granted_by_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `suite_role_permissions_permission_id_foreign` FOREIGN KEY (`permission_id`) REFERENCES `suite_permissions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `suite_role_permissions_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_sequences`
--

DROP TABLE IF EXISTS `suite_sequences`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_sequences` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `key` varchar(80) NOT NULL,
  `current` bigint(20) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_sequences_workspace_id_key_unique` (`workspace_id`,`key`),
  CONSTRAINT `suite_sequences_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_settings`
--

DROP TABLE IF EXISTS `suite_settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_settings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `app` varchar(30) NOT NULL,
  `settings` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`settings`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_settings_workspace_id_app_unique` (`workspace_id`,`app`),
  CONSTRAINT `suite_settings_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_subscription_items`
--

DROP TABLE IF EXISTS `suite_subscription_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_subscription_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `subscription_id` bigint(20) unsigned NOT NULL,
  `kind` varchar(20) NOT NULL DEFAULT 'addon_app',
  `app` varchar(40) DEFAULT NULL,
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `price` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `suite_subscription_items_kind_index` (`subscription_id`,`kind`),
  CONSTRAINT `suite_subscription_items_subscription_id_foreign` FOREIGN KEY (`subscription_id`) REFERENCES `suite_subscriptions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_subscriptions`
--

DROP TABLE IF EXISTS `suite_subscriptions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_subscriptions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `suite_plan_id` bigint(20) unsigned NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `current_period_start` timestamp NULL DEFAULT NULL,
  `current_period_end` timestamp NULL DEFAULT NULL,
  `trial_ends_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `payment_id` bigint(20) unsigned DEFAULT NULL,
  `price_paid` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `suite_subscriptions_suite_plan_id_foreign` (`suite_plan_id`),
  KEY `suite_subscriptions_payment_id_foreign` (`payment_id`),
  KEY `suite_subscriptions_status_index` (`workspace_id`,`status`),
  KEY `suite_subscriptions_renewal_index` (`status`,`current_period_end`),
  CONSTRAINT `suite_subscriptions_payment_id_foreign` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `suite_subscriptions_suite_plan_id_foreign` FOREIGN KEY (`suite_plan_id`) REFERENCES `suite_plans` (`id`),
  CONSTRAINT `suite_subscriptions_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_taggings`
--

DROP TABLE IF EXISTS `suite_taggings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_taggings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `tag_id` bigint(20) unsigned NOT NULL,
  `subject_type` varchar(40) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `tagged_by_member_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_taggings_row_unique` (`tag_id`,`subject_type`,`subject_id`),
  KEY `suite_taggings_tagged_by_member_id_foreign` (`tagged_by_member_id`),
  KEY `suite_taggings_subject_index` (`workspace_id`,`subject_type`,`subject_id`),
  CONSTRAINT `suite_taggings_tag_id_foreign` FOREIGN KEY (`tag_id`) REFERENCES `suite_tags` (`id`) ON DELETE CASCADE,
  CONSTRAINT `suite_taggings_tagged_by_member_id_foreign` FOREIGN KEY (`tagged_by_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `suite_taggings_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_tags`
--

DROP TABLE IF EXISTS `suite_tags`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_tags` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `app` varchar(40) DEFAULT NULL,
  `name` varchar(60) NOT NULL,
  `slug` varchar(80) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_tags_slug_unique` (`workspace_id`,`slug`),
  CONSTRAINT `suite_tags_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_user_permissions`
--

DROP TABLE IF EXISTS `suite_user_permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_user_permissions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `member_id` bigint(20) unsigned NOT NULL,
  `permission_id` bigint(20) unsigned NOT NULL,
  `effect` varchar(10) NOT NULL DEFAULT 'allow',
  `granted_by_member_id` bigint(20) unsigned DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_user_permissions_pair_unique` (`workspace_id`,`member_id`,`permission_id`),
  KEY `suite_user_permissions_member_id_foreign` (`member_id`),
  KEY `suite_user_permissions_permission_id_foreign` (`permission_id`),
  KEY `suite_user_permissions_granted_by_member_id_foreign` (`granted_by_member_id`),
  CONSTRAINT `suite_user_permissions_granted_by_member_id_foreign` FOREIGN KEY (`granted_by_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `suite_user_permissions_member_id_foreign` FOREIGN KEY (`member_id`) REFERENCES `suite_members` (`id`) ON DELETE CASCADE,
  CONSTRAINT `suite_user_permissions_permission_id_foreign` FOREIGN KEY (`permission_id`) REFERENCES `suite_permissions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `suite_user_permissions_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_views`
--

DROP TABLE IF EXISTS `suite_views`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_views` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `app` varchar(40) NOT NULL,
  `subject_type` varchar(40) NOT NULL,
  `name` varchar(80) NOT NULL,
  `filters` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`filters`)),
  `sort_by` varchar(40) DEFAULT NULL,
  `sort_dir` varchar(4) NOT NULL DEFAULT 'desc',
  `is_shared` tinyint(1) NOT NULL DEFAULT 0,
  `owner_member_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_views_name_unique` (`workspace_id`,`subject_type`,`name`),
  KEY `suite_views_owner_member_id_foreign` (`owner_member_id`),
  KEY `suite_views_subject_index` (`workspace_id`,`subject_type`),
  CONSTRAINT `suite_views_owner_member_id_foreign` FOREIGN KEY (`owner_member_id`) REFERENCES `suite_members` (`id`) ON DELETE CASCADE,
  CONSTRAINT `suite_views_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `suite_workspaces`
--

DROP TABLE IF EXISTS `suite_workspaces`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `suite_workspaces` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(160) NOT NULL,
  `legal_name` varchar(255) DEFAULT NULL,
  `organization_code` varchar(40) DEFAULT NULL,
  `slug` varchar(180) NOT NULL,
  `category` varchar(40) NOT NULL DEFAULT 'other',
  `industry` varchar(80) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `phone` varchar(40) DEFAULT NULL,
  `email` varchar(160) DEFAULT NULL,
  `address` varchar(300) DEFAULT NULL,
  `website` varchar(255) DEFAULT NULL,
  `logo_url` varchar(500) DEFAULT NULL,
  `tax_registration_number` varchar(60) DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `timezone` varchar(64) NOT NULL DEFAULT 'Asia/Yangon',
  `fiscal_month_start` tinyint(3) unsigned NOT NULL DEFAULT 4,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `owner_id` bigint(20) unsigned DEFAULT NULL,
  `business_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `parent_workspace_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `suite_workspaces_slug_unique` (`slug`),
  UNIQUE KEY `suite_workspaces_org_code_unique` (`organization_code`),
  KEY `suite_workspaces_owner_id_index` (`owner_id`),
  KEY `suite_workspaces_status_category_index` (`status`,`category`),
  KEY `suite_workspaces_business_id_index` (`business_id`),
  KEY `suite_workspaces_parent_index` (`parent_workspace_id`),
  CONSTRAINT `suite_workspaces_business_id_foreign` FOREIGN KEY (`business_id`) REFERENCES `businesses` (`id`) ON DELETE SET NULL,
  CONSTRAINT `suite_workspaces_owner_id_foreign` FOREIGN KEY (`owner_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `suite_workspaces_parent_workspace_id_foreign` FOREIGN KEY (`parent_workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `taxi_drivers`
--

DROP TABLE IF EXISTS `taxi_drivers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `taxi_drivers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `status` varchar(12) NOT NULL DEFAULT 'pending',
  `online` tinyint(1) NOT NULL DEFAULT 0,
  `vehicle_type_id` bigint(20) unsigned NOT NULL,
  `vehicle_make` varchar(60) NOT NULL,
  `vehicle_model` varchar(60) NOT NULL,
  `vehicle_color` varchar(40) NOT NULL,
  `vehicle_year` smallint(5) unsigned DEFAULT NULL,
  `plate_number` varchar(30) NOT NULL,
  `license_number` varchar(60) NOT NULL,
  `license_expiry` date DEFAULT NULL,
  `nrc_number` varchar(60) DEFAULT NULL,
  `service_area` varchar(120) DEFAULT NULL,
  `current_lat` decimal(10,7) DEFAULT NULL,
  `current_lng` decimal(10,7) DEFAULT NULL,
  `heading` decimal(5,2) DEFAULT NULL,
  `accuracy` decimal(8,2) DEFAULT NULL,
  `location_updated_at` timestamp NULL DEFAULT NULL,
  `last_online_at` timestamp NULL DEFAULT NULL,
  `rating_avg` decimal(3,2) NOT NULL DEFAULT 5.00,
  `ratings_count` int(10) unsigned NOT NULL DEFAULT 0,
  `completed_rides` int(10) unsigned NOT NULL DEFAULT 0,
  `cancelled_rides` int(10) unsigned NOT NULL DEFAULT 0,
  `approved_at` timestamp NULL DEFAULT NULL,
  `rejected_at` timestamp NULL DEFAULT NULL,
  `suspended_at` timestamp NULL DEFAULT NULL,
  `rejection_reason` varchar(255) DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `destination_lat` decimal(10,7) DEFAULT NULL,
  `destination_lng` decimal(10,7) DEFAULT NULL,
  `destination_address` varchar(255) DEFAULT NULL,
  `destination_expires_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `taxi_drivers_user_id_unique` (`user_id`),
  KEY `taxi_drivers_status_online_index` (`status`,`online`),
  KEY `taxi_drivers_vehicle_type_id_status_online_index` (`vehicle_type_id`,`status`,`online`),
  KEY `taxi_drivers_current_lat_current_lng_index` (`current_lat`,`current_lng`),
  CONSTRAINT `taxi_drivers_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `taxi_drivers_vehicle_type_id_foreign` FOREIGN KEY (`vehicle_type_id`) REFERENCES `taxi_vehicle_types` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `taxi_fixed_routes`
--

DROP TABLE IF EXISTS `taxi_fixed_routes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `taxi_fixed_routes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(40) NOT NULL,
  `name` varchar(120) NOT NULL,
  `vehicle_type_id` bigint(20) unsigned DEFAULT NULL,
  `pickup_lat` decimal(10,7) NOT NULL,
  `pickup_lng` decimal(10,7) NOT NULL,
  `pickup_address` varchar(255) NOT NULL,
  `pickup_radius_m` int(10) unsigned NOT NULL DEFAULT 1000,
  `dropoff_lat` decimal(10,7) NOT NULL,
  `dropoff_lng` decimal(10,7) NOT NULL,
  `dropoff_address` varchar(255) NOT NULL,
  `dropoff_radius_m` int(10) unsigned NOT NULL DEFAULT 1000,
  `fare` bigint(20) NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `bidirectional` tinyint(1) NOT NULL DEFAULT 1,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 0,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `taxi_fixed_routes_code_unique` (`code`),
  KEY `taxi_fixed_routes_vehicle_type_id_foreign` (`vehicle_type_id`),
  KEY `taxi_fixed_routes_is_active_sort_order_index` (`is_active`,`sort_order`),
  CONSTRAINT `taxi_fixed_routes_vehicle_type_id_foreign` FOREIGN KEY (`vehicle_type_id`) REFERENCES `taxi_vehicle_types` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `taxi_promotion_redemptions`
--

DROP TABLE IF EXISTS `taxi_promotion_redemptions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `taxi_promotion_redemptions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `promotion_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `ride_id` bigint(20) unsigned DEFAULT NULL,
  `quote_id` bigint(20) unsigned DEFAULT NULL,
  `code` varchar(40) NOT NULL,
  `discount_amount` bigint(20) NOT NULL DEFAULT 0,
  `status` varchar(12) NOT NULL DEFAULT 'applied',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `taxi_promotion_redemptions_quote_id_foreign` (`quote_id`),
  KEY `taxi_promotion_redemptions_promotion_id_user_id_index` (`promotion_id`,`user_id`),
  KEY `taxi_promotion_redemptions_user_id_status_index` (`user_id`,`status`),
  KEY `taxi_promotion_redemptions_ride_id_index` (`ride_id`),
  CONSTRAINT `taxi_promotion_redemptions_promotion_id_foreign` FOREIGN KEY (`promotion_id`) REFERENCES `taxi_promotions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `taxi_promotion_redemptions_quote_id_foreign` FOREIGN KEY (`quote_id`) REFERENCES `taxi_quotes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `taxi_promotion_redemptions_ride_id_foreign` FOREIGN KEY (`ride_id`) REFERENCES `taxi_rides` (`id`) ON DELETE SET NULL,
  CONSTRAINT `taxi_promotion_redemptions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `taxi_promotions`
--

DROP TABLE IF EXISTS `taxi_promotions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `taxi_promotions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(40) NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `type` varchar(12) NOT NULL DEFAULT 'percent',
  `value` bigint(20) unsigned NOT NULL DEFAULT 0,
  `max_discount` bigint(20) DEFAULT NULL,
  `min_fare` bigint(20) NOT NULL DEFAULT 0,
  `vehicle_type_id` bigint(20) unsigned DEFAULT NULL,
  `first_ride_only` tinyint(1) NOT NULL DEFAULT 0,
  `usage_limit` int(10) unsigned DEFAULT NULL,
  `per_user_limit` smallint(5) unsigned NOT NULL DEFAULT 1,
  `used_count` int(10) unsigned NOT NULL DEFAULT 0,
  `starts_at` timestamp NULL DEFAULT NULL,
  `ends_at` timestamp NULL DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `taxi_promotions_code_unique` (`code`),
  KEY `taxi_promotions_vehicle_type_id_foreign` (`vehicle_type_id`),
  KEY `taxi_promotions_is_active_starts_at_ends_at_index` (`is_active`,`starts_at`,`ends_at`),
  CONSTRAINT `taxi_promotions_vehicle_type_id_foreign` FOREIGN KEY (`vehicle_type_id`) REFERENCES `taxi_vehicle_types` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `taxi_quotes`
--

DROP TABLE IF EXISTS `taxi_quotes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `taxi_quotes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `token` varchar(40) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `vehicle_type_id` bigint(20) unsigned NOT NULL,
  `pickup_lat` decimal(10,7) NOT NULL,
  `pickup_lng` decimal(10,7) NOT NULL,
  `pickup_address` varchar(255) NOT NULL,
  `dropoff_lat` decimal(10,7) NOT NULL,
  `dropoff_lng` decimal(10,7) NOT NULL,
  `dropoff_address` varchar(255) NOT NULL,
  `distance_km` decimal(8,2) NOT NULL,
  `duration_minutes` smallint(5) unsigned NOT NULL,
  `surge_multiplier` decimal(4,2) NOT NULL DEFAULT 1.00,
  `base_fare` bigint(20) NOT NULL,
  `distance_fare` bigint(20) NOT NULL,
  `time_fare` bigint(20) NOT NULL,
  `minimum_adjustment` bigint(20) NOT NULL DEFAULT 0,
  `total_fare` bigint(20) NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `payment_method` varchar(10) NOT NULL DEFAULT 'cash',
  `expires_at` timestamp NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `fare_mode` varchar(12) NOT NULL DEFAULT 'metered',
  `fixed_route_id` bigint(20) unsigned DEFAULT NULL,
  `stops` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`stops`)),
  `scheduled_at` timestamp NULL DEFAULT NULL,
  `has_luggage` tinyint(1) NOT NULL DEFAULT 0,
  `offered_fare` bigint(20) DEFAULT NULL,
  `night_surcharge` bigint(20) NOT NULL DEFAULT 0,
  `weather_surcharge` bigint(20) NOT NULL DEFAULT 0,
  `luggage_fee` bigint(20) NOT NULL DEFAULT 0,
  `fare_min` bigint(20) DEFAULT NULL,
  `fare_max` bigint(20) DEFAULT NULL,
  `peak_surcharge` bigint(20) NOT NULL DEFAULT 0,
  `promotion_id` bigint(20) unsigned DEFAULT NULL,
  `promotion_code` varchar(40) DEFAULT NULL,
  `discount_amount` bigint(20) NOT NULL DEFAULT 0,
  `preferences` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`preferences`)),
  `pickup_note` varchar(160) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `taxi_quotes_token_unique` (`token`),
  KEY `taxi_quotes_vehicle_type_id_foreign` (`vehicle_type_id`),
  KEY `taxi_quotes_user_id_expires_at_index` (`user_id`,`expires_at`),
  KEY `taxi_quotes_fixed_route_id_foreign` (`fixed_route_id`),
  KEY `taxi_quotes_fare_mode_expires_at_index` (`fare_mode`,`expires_at`),
  KEY `taxi_quotes_promotion_id_foreign` (`promotion_id`),
  CONSTRAINT `taxi_quotes_fixed_route_id_foreign` FOREIGN KEY (`fixed_route_id`) REFERENCES `taxi_fixed_routes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `taxi_quotes_promotion_id_foreign` FOREIGN KEY (`promotion_id`) REFERENCES `taxi_promotions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `taxi_quotes_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `taxi_quotes_vehicle_type_id_foreign` FOREIGN KEY (`vehicle_type_id`) REFERENCES `taxi_vehicle_types` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `taxi_ride_counters`
--

DROP TABLE IF EXISTS `taxi_ride_counters`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `taxi_ride_counters` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ride_id` bigint(20) unsigned NOT NULL,
  `driver_id` bigint(20) unsigned NOT NULL,
  `offer_id` bigint(20) unsigned DEFAULT NULL,
  `amount` bigint(20) NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `status` varchar(12) NOT NULL DEFAULT 'pending',
  `expires_at` timestamp NOT NULL,
  `responded_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `taxi_ride_counters_offer_id_foreign` (`offer_id`),
  KEY `taxi_ride_counters_ride_id_status_expires_at_index` (`ride_id`,`status`,`expires_at`),
  KEY `taxi_ride_counters_driver_id_status_index` (`driver_id`,`status`),
  CONSTRAINT `taxi_ride_counters_driver_id_foreign` FOREIGN KEY (`driver_id`) REFERENCES `taxi_drivers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `taxi_ride_counters_offer_id_foreign` FOREIGN KEY (`offer_id`) REFERENCES `taxi_ride_offers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `taxi_ride_counters_ride_id_foreign` FOREIGN KEY (`ride_id`) REFERENCES `taxi_rides` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `taxi_ride_events`
--

DROP TABLE IF EXISTS `taxi_ride_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `taxi_ride_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ride_id` bigint(20) unsigned NOT NULL,
  `actor_id` bigint(20) unsigned DEFAULT NULL,
  `type` varchar(30) NOT NULL,
  `message` varchar(255) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`data`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `taxi_ride_events_actor_id_foreign` (`actor_id`),
  KEY `taxi_ride_events_ride_id_id_index` (`ride_id`,`id`),
  CONSTRAINT `taxi_ride_events_actor_id_foreign` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `taxi_ride_events_ride_id_foreign` FOREIGN KEY (`ride_id`) REFERENCES `taxi_rides` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `taxi_ride_issues`
--

DROP TABLE IF EXISTS `taxi_ride_issues`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `taxi_ride_issues` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ride_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `type` varchar(24) NOT NULL,
  `subject` varchar(120) NOT NULL,
  `description` text NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'open',
  `resolution` text DEFAULT NULL,
  `resolved_by` bigint(20) unsigned DEFAULT NULL,
  `resolved_at` timestamp NULL DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `taxi_ride_issues_resolved_by_foreign` (`resolved_by`),
  KEY `taxi_ride_issues_status_type_index` (`status`,`type`),
  KEY `taxi_ride_issues_ride_id_status_index` (`ride_id`,`status`),
  KEY `taxi_ride_issues_user_id_status_index` (`user_id`,`status`),
  CONSTRAINT `taxi_ride_issues_resolved_by_foreign` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `taxi_ride_issues_ride_id_foreign` FOREIGN KEY (`ride_id`) REFERENCES `taxi_rides` (`id`) ON DELETE CASCADE,
  CONSTRAINT `taxi_ride_issues_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `taxi_ride_offers`
--

DROP TABLE IF EXISTS `taxi_ride_offers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `taxi_ride_offers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ride_id` bigint(20) unsigned NOT NULL,
  `driver_id` bigint(20) unsigned NOT NULL,
  `status` varchar(10) NOT NULL DEFAULT 'pending',
  `distance_km` decimal(6,2) DEFAULT NULL,
  `eta_minutes` smallint(5) unsigned DEFAULT NULL,
  `expires_at` timestamp NOT NULL,
  `responded_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `taxi_ride_offers_ride_id_driver_id_unique` (`ride_id`,`driver_id`),
  KEY `taxi_ride_offers_driver_id_status_expires_at_index` (`driver_id`,`status`,`expires_at`),
  CONSTRAINT `taxi_ride_offers_driver_id_foreign` FOREIGN KEY (`driver_id`) REFERENCES `taxi_drivers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `taxi_ride_offers_ride_id_foreign` FOREIGN KEY (`ride_id`) REFERENCES `taxi_rides` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `taxi_ride_stops`
--

DROP TABLE IF EXISTS `taxi_ride_stops`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `taxi_ride_stops` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ride_id` bigint(20) unsigned NOT NULL,
  `sequence` tinyint(3) unsigned NOT NULL,
  `latitude` decimal(10,7) NOT NULL,
  `longitude` decimal(10,7) NOT NULL,
  `address` varchar(255) NOT NULL,
  `status` varchar(12) NOT NULL DEFAULT 'pending',
  `arrived_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `taxi_ride_stops_ride_id_sequence_unique` (`ride_id`,`sequence`),
  CONSTRAINT `taxi_ride_stops_ride_id_foreign` FOREIGN KEY (`ride_id`) REFERENCES `taxi_rides` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `taxi_ride_track_points`
--

DROP TABLE IF EXISTS `taxi_ride_track_points`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `taxi_ride_track_points` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ride_id` bigint(20) unsigned NOT NULL,
  `driver_id` bigint(20) unsigned DEFAULT NULL,
  `sequence` int(10) unsigned NOT NULL,
  `latitude` decimal(10,7) NOT NULL,
  `longitude` decimal(10,7) NOT NULL,
  `heading` decimal(5,2) DEFAULT NULL,
  `speed_kph` decimal(6,2) DEFAULT NULL,
  `accuracy` decimal(8,2) DEFAULT NULL,
  `segment_km` decimal(8,3) NOT NULL DEFAULT 0.000,
  `cumulative_km` decimal(10,3) NOT NULL DEFAULT 0.000,
  `recorded_at` timestamp NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `taxi_ride_track_points_ride_id_sequence_unique` (`ride_id`,`sequence`),
  KEY `taxi_ride_track_points_driver_id_foreign` (`driver_id`),
  KEY `taxi_ride_track_points_ride_id_recorded_at_index` (`ride_id`,`recorded_at`),
  CONSTRAINT `taxi_ride_track_points_driver_id_foreign` FOREIGN KEY (`driver_id`) REFERENCES `taxi_drivers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `taxi_ride_track_points_ride_id_foreign` FOREIGN KEY (`ride_id`) REFERENCES `taxi_rides` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `taxi_rides`
--

DROP TABLE IF EXISTS `taxi_rides`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `taxi_rides` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(20) NOT NULL,
  `rider_id` bigint(20) unsigned NOT NULL,
  `driver_id` bigint(20) unsigned DEFAULT NULL,
  `vehicle_type_id` bigint(20) unsigned NOT NULL,
  `quote_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(15) NOT NULL DEFAULT 'searching',
  `payment_method` varchar(10) NOT NULL DEFAULT 'cash',
  `pickup_lat` decimal(10,7) NOT NULL,
  `pickup_lng` decimal(10,7) NOT NULL,
  `pickup_address` varchar(255) NOT NULL,
  `dropoff_lat` decimal(10,7) NOT NULL,
  `dropoff_lng` decimal(10,7) NOT NULL,
  `dropoff_address` varchar(255) NOT NULL,
  `distance_km` decimal(8,2) NOT NULL,
  `duration_minutes` smallint(5) unsigned NOT NULL,
  `surge_multiplier` decimal(4,2) NOT NULL DEFAULT 1.00,
  `base_fare` bigint(20) NOT NULL DEFAULT 0,
  `distance_fare` bigint(20) NOT NULL DEFAULT 0,
  `time_fare` bigint(20) NOT NULL DEFAULT 0,
  `waiting_fare` bigint(20) NOT NULL DEFAULT 0,
  `estimated_fare` bigint(20) NOT NULL,
  `final_fare` bigint(20) DEFAULT NULL,
  `platform_fee` bigint(20) NOT NULL DEFAULT 0,
  `driver_earnings` bigint(20) NOT NULL DEFAULT 0,
  `cancellation_fee` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `notes` varchar(255) DEFAULT NULL,
  `search_expires_at` timestamp NULL DEFAULT NULL,
  `assigned_at` timestamp NULL DEFAULT NULL,
  `arrived_at` timestamp NULL DEFAULT NULL,
  `started_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `cancelled_by` varchar(10) DEFAULT NULL,
  `cancellation_reason` varchar(255) DEFAULT NULL,
  `rider_rating` tinyint(3) unsigned DEFAULT NULL,
  `driver_rating` tinyint(3) unsigned DEFAULT NULL,
  `rider_review` text DEFAULT NULL,
  `driver_review` text DEFAULT NULL,
  `rider_rated_at` timestamp NULL DEFAULT NULL,
  `driver_rated_at` timestamp NULL DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `actual_distance_km` decimal(10,3) DEFAULT NULL,
  `actual_duration_minutes` smallint(5) unsigned DEFAULT NULL,
  `fare_basis` varchar(12) NOT NULL DEFAULT 'estimate',
  `tracked_points` int(10) unsigned NOT NULL DEFAULT 0,
  `fare_mode` varchar(12) NOT NULL DEFAULT 'metered',
  `fixed_route_id` bigint(20) unsigned DEFAULT NULL,
  `scheduled_at` timestamp NULL DEFAULT NULL,
  `scheduled_dispatch_at` timestamp NULL DEFAULT NULL,
  `offered_fare` bigint(20) DEFAULT NULL,
  `agreed_fare` bigint(20) DEFAULT NULL,
  `night_surcharge` bigint(20) NOT NULL DEFAULT 0,
  `weather_surcharge` bigint(20) NOT NULL DEFAULT 0,
  `luggage_fee` bigint(20) NOT NULL DEFAULT 0,
  `toll_fee` bigint(20) NOT NULL DEFAULT 0,
  `parking_fee` bigint(20) NOT NULL DEFAULT 0,
  `surcharge_total` bigint(20) NOT NULL DEFAULT 0,
  `tip_amount` bigint(20) NOT NULL DEFAULT 0,
  `fare_min` bigint(20) DEFAULT NULL,
  `fare_max` bigint(20) DEFAULT NULL,
  `payment_reference` varchar(80) DEFAULT NULL,
  `payment_confirmed_at` timestamp NULL DEFAULT NULL,
  `peak_surcharge` bigint(20) NOT NULL DEFAULT 0,
  `promotion_id` bigint(20) unsigned DEFAULT NULL,
  `promotion_code` varchar(40) DEFAULT NULL,
  `discount_amount` bigint(20) NOT NULL DEFAULT 0,
  `preferences` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`preferences`)),
  `pickup_note` varchar(160) DEFAULT NULL,
  `pickup_pin` varchar(4) DEFAULT NULL,
  `pickup_verified_at` timestamp NULL DEFAULT NULL,
  `share_token` varchar(48) DEFAULT NULL,
  `share_expires_at` timestamp NULL DEFAULT NULL,
  `invoice_token` varchar(48) DEFAULT NULL,
  `invoice_shared_by` varchar(12) DEFAULT NULL,
  `invoice_shared_at` timestamp NULL DEFAULT NULL,
  `invoice_expires_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `taxi_rides_code_unique` (`code`),
  UNIQUE KEY `taxi_rides_share_token_unique` (`share_token`),
  UNIQUE KEY `taxi_rides_invoice_token_unique` (`invoice_token`),
  KEY `taxi_rides_vehicle_type_id_foreign` (`vehicle_type_id`),
  KEY `taxi_rides_quote_id_foreign` (`quote_id`),
  KEY `taxi_rides_rider_id_status_index` (`rider_id`,`status`),
  KEY `taxi_rides_driver_id_status_index` (`driver_id`,`status`),
  KEY `taxi_rides_status_created_at_index` (`status`,`created_at`),
  KEY `taxi_rides_fixed_route_id_foreign` (`fixed_route_id`),
  KEY `taxi_rides_status_scheduled_dispatch_at_index` (`status`,`scheduled_dispatch_at`),
  KEY `taxi_rides_rider_id_tip_amount_index` (`rider_id`,`tip_amount`),
  KEY `taxi_rides_promotion_id_foreign` (`promotion_id`),
  KEY `taxi_rides_promotion_code_index` (`promotion_code`),
  CONSTRAINT `taxi_rides_driver_id_foreign` FOREIGN KEY (`driver_id`) REFERENCES `taxi_drivers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `taxi_rides_fixed_route_id_foreign` FOREIGN KEY (`fixed_route_id`) REFERENCES `taxi_fixed_routes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `taxi_rides_promotion_id_foreign` FOREIGN KEY (`promotion_id`) REFERENCES `taxi_promotions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `taxi_rides_quote_id_foreign` FOREIGN KEY (`quote_id`) REFERENCES `taxi_quotes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `taxi_rides_rider_id_foreign` FOREIGN KEY (`rider_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `taxi_rides_vehicle_type_id_foreign` FOREIGN KEY (`vehicle_type_id`) REFERENCES `taxi_vehicle_types` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `taxi_safety_contacts`
--

DROP TABLE IF EXISTS `taxi_safety_contacts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `taxi_safety_contacts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `name` varchar(80) NOT NULL,
  `phone` varchar(40) NOT NULL,
  `relationship` varchar(40) DEFAULT NULL,
  `is_primary` tinyint(1) NOT NULL DEFAULT 0,
  `notify_on_ride` tinyint(1) NOT NULL DEFAULT 1,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `taxi_safety_contacts_user_id_is_primary_index` (`user_id`,`is_primary`),
  CONSTRAINT `taxi_safety_contacts_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `taxi_safety_events`
--

DROP TABLE IF EXISTS `taxi_safety_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `taxi_safety_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `ride_id` bigint(20) unsigned DEFAULT NULL,
  `type` varchar(24) NOT NULL DEFAULT 'sos',
  `status` varchar(16) NOT NULL DEFAULT 'open',
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `message` text DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `resolved_by` bigint(20) unsigned DEFAULT NULL,
  `resolved_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `taxi_safety_events_resolved_by_foreign` (`resolved_by`),
  KEY `taxi_safety_events_status_type_index` (`status`,`type`),
  KEY `taxi_safety_events_ride_id_type_index` (`ride_id`,`type`),
  KEY `taxi_safety_events_user_id_status_index` (`user_id`,`status`),
  CONSTRAINT `taxi_safety_events_resolved_by_foreign` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `taxi_safety_events_ride_id_foreign` FOREIGN KEY (`ride_id`) REFERENCES `taxi_rides` (`id`) ON DELETE SET NULL,
  CONSTRAINT `taxi_safety_events_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `taxi_saved_places`
--

DROP TABLE IF EXISTS `taxi_saved_places`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `taxi_saved_places` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `label` varchar(60) NOT NULL,
  `type` varchar(20) NOT NULL DEFAULT 'custom',
  `address` varchar(255) NOT NULL,
  `latitude` decimal(10,7) NOT NULL,
  `longitude` decimal(10,7) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `taxi_saved_places_user_id_created_at_index` (`user_id`,`created_at`),
  CONSTRAINT `taxi_saved_places_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `taxi_vehicle_types`
--

DROP TABLE IF EXISTS `taxi_vehicle_types`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `taxi_vehicle_types` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(30) NOT NULL,
  `name` varchar(80) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `icon` varchar(40) NOT NULL DEFAULT 'local_taxi',
  `capacity` tinyint(3) unsigned NOT NULL DEFAULT 4,
  `base_fare` bigint(20) NOT NULL DEFAULT 0,
  `per_km_fare` bigint(20) NOT NULL DEFAULT 0,
  `kilometre_fare` bigint(20) DEFAULT NULL,
  `per_minute_fare` bigint(20) NOT NULL DEFAULT 0,
  `minimum_fare` bigint(20) NOT NULL DEFAULT 0,
  `cancellation_fee` bigint(20) NOT NULL DEFAULT 0,
  `waiting_per_minute` bigint(20) NOT NULL DEFAULT 0,
  `platform_fee_bps` smallint(5) unsigned DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 0,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `fare_modes` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`fare_modes`)),
  `default_fare_mode` varchar(12) NOT NULL DEFAULT 'metered',
  `luggage_fee` bigint(20) NOT NULL DEFAULT 0,
  `night_surcharge_bps` smallint(5) unsigned DEFAULT NULL,
  `long_distance_after_km` decimal(6,2) NOT NULL DEFAULT 0.00,
  `long_distance_per_km_fare` bigint(20) NOT NULL DEFAULT 0,
  `max_fare` bigint(20) NOT NULL DEFAULT 0,
  `peak_surcharge_bps` smallint(5) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `taxi_vehicle_types_code_unique` (`code`),
  KEY `taxi_vehicle_types_is_active_sort_order_index` (`is_active`,`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `tour_bookings`
--

DROP TABLE IF EXISTS `tour_bookings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `tour_bookings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `reference` varchar(40) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `tour_id` bigint(20) unsigned NOT NULL,
  `tour_departure_id` bigint(20) unsigned NOT NULL,
  `provider_user_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'confirmed',
  `payment_status` varchar(20) NOT NULL DEFAULT 'paid',
  `participants` smallint(5) unsigned NOT NULL,
  `contact_name` varchar(120) NOT NULL,
  `contact_phone` varchar(30) DEFAULT NULL,
  `contact_email` varchar(190) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `subtotal` bigint(20) unsigned NOT NULL,
  `service_fee` bigint(20) unsigned NOT NULL DEFAULT 0,
  `total` bigint(20) unsigned NOT NULL,
  `currency` varchar(3) NOT NULL,
  `refund_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `cancelled_by` bigint(20) unsigned DEFAULT NULL,
  `cancel_reason` varchar(300) DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `settled_at` timestamp NULL DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tour_bookings_reference_unique` (`reference`),
  KEY `tour_bookings_tour_departure_id_foreign` (`tour_departure_id`),
  KEY `tour_bookings_cancelled_by_foreign` (`cancelled_by`),
  KEY `tour_bookings_user_id_status_index` (`user_id`,`status`),
  KEY `tour_bookings_tour_id_status_index` (`tour_id`,`status`),
  KEY `tour_bookings_provider_user_id_status_index` (`provider_user_id`,`status`),
  CONSTRAINT `tour_bookings_cancelled_by_foreign` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `tour_bookings_provider_user_id_foreign` FOREIGN KEY (`provider_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `tour_bookings_tour_departure_id_foreign` FOREIGN KEY (`tour_departure_id`) REFERENCES `tour_departures` (`id`) ON DELETE CASCADE,
  CONSTRAINT `tour_bookings_tour_id_foreign` FOREIGN KEY (`tour_id`) REFERENCES `tours` (`id`) ON DELETE CASCADE,
  CONSTRAINT `tour_bookings_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `tour_departures`
--

DROP TABLE IF EXISTS `tour_departures`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `tour_departures` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `tour_id` bigint(20) unsigned NOT NULL,
  `starts_at` datetime NOT NULL,
  `ends_at` datetime DEFAULT NULL,
  `capacity` smallint(5) unsigned NOT NULL DEFAULT 20,
  `participants` smallint(5) unsigned NOT NULL DEFAULT 0,
  `price` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'scheduled',
  `sales_start_at` datetime DEFAULT NULL,
  `sales_end_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `tour_departures_tour_id_starts_at_index` (`tour_id`,`starts_at`),
  KEY `tour_departures_status_starts_at_index` (`status`,`starts_at`),
  CONSTRAINT `tour_departures_tour_id_foreign` FOREIGN KEY (`tour_id`) REFERENCES `tours` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `tours`
--

DROP TABLE IF EXISTS `tours`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `tours` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(160) NOT NULL,
  `title` varchar(160) NOT NULL,
  `summary` varchar(500) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `category` varchar(40) NOT NULL DEFAULT 'day_trip',
  `city` varchar(120) NOT NULL,
  `meeting_point` varchar(255) DEFAULT NULL,
  `duration_minutes` smallint(5) unsigned NOT NULL DEFAULT 240,
  `includes` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`includes`)),
  `excludes` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`excludes`)),
  `images` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`images`)),
  `cover_image_url` varchar(500) DEFAULT NULL,
  `base_price` bigint(20) unsigned NOT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `min_participants` smallint(5) unsigned NOT NULL DEFAULT 1,
  `max_participants` smallint(5) unsigned NOT NULL DEFAULT 20,
  `operator_name` varchar(160) NOT NULL,
  `provider_user_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `published_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tours_slug_unique` (`slug`),
  KEY `tours_city_status_index` (`city`,`status`),
  KEY `tours_category_status_index` (`category`,`status`),
  KEY `tours_provider_user_id_status_index` (`provider_user_id`,`status`),
  CONSTRAINT `tours_provider_user_id_foreign` FOREIGN KEY (`provider_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_audit_events`
--

DROP TABLE IF EXISTS `trade_audit_events`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_audit_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `subject_type` varchar(40) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `organization_id` bigint(20) unsigned DEFAULT NULL,
  `actor_user_id` bigint(20) unsigned DEFAULT NULL,
  `actor_role` varchar(20) DEFAULT NULL,
  `action` varchar(60) NOT NULL,
  `from_status` varchar(24) DEFAULT NULL,
  `to_status` varchar(24) DEFAULT NULL,
  `reason` varchar(500) DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `previous_hash` char(64) DEFAULT NULL,
  `hash` char(64) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_audit_events_hash_unique` (`hash`),
  KEY `trade_audit_events_actor_user_id_foreign` (`actor_user_id`),
  KEY `trade_audit_events_subject_type_subject_id_id_index` (`subject_type`,`subject_id`,`id`),
  KEY `trade_audit_events_organization_id_created_at_index` (`organization_id`,`created_at`),
  KEY `trade_audit_events_action_created_at_index` (`action`,`created_at`),
  CONSTRAINT `trade_audit_events_actor_user_id_foreign` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_audit_events_organization_id_foreign` FOREIGN KEY (`organization_id`) REFERENCES `trade_organizations` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_categories`
--

DROP TABLE IF EXISTS `trade_categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `parent_id` bigint(20) unsigned DEFAULT NULL,
  `slug` varchar(80) NOT NULL,
  `name_en` varchar(120) NOT NULL,
  `name_my` varchar(120) DEFAULT NULL,
  `icon` varchar(80) DEFAULT NULL,
  `applies_to` varchar(16) NOT NULL DEFAULT 'all',
  `position` smallint(5) unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_categories_slug_unique` (`slug`),
  KEY `trade_categories_parent_id_foreign` (`parent_id`),
  KEY `trade_categories_applies_to_is_active_position_index` (`applies_to`,`is_active`,`position`),
  CONSTRAINT `trade_categories_parent_id_foreign` FOREIGN KEY (`parent_id`) REFERENCES `trade_categories` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_contracts`
--

DROP TABLE IF EXISTS `trade_contracts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_contracts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(40) NOT NULL,
  `type` varchar(20) NOT NULL DEFAULT 'sales',
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `buyer_org_id` bigint(20) unsigned DEFAULT NULL,
  `seller_org_id` bigint(20) unsigned DEFAULT NULL,
  `source_type` varchar(20) DEFAULT NULL,
  `source_id` bigint(20) unsigned DEFAULT NULL,
  `currency` char(3) NOT NULL DEFAULT 'MMK',
  `currency_exponent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `value` bigint(20) unsigned NOT NULL DEFAULT 0,
  `starts_at` timestamp NULL DEFAULT NULL,
  `ends_at` timestamp NULL DEFAULT NULL,
  `terms` longtext DEFAULT NULL,
  `buyer_signer_name` varchar(160) DEFAULT NULL,
  `buyer_signed_at` timestamp NULL DEFAULT NULL,
  `buyer_signed_by` bigint(20) unsigned DEFAULT NULL,
  `seller_signer_name` varchar(160) DEFAULT NULL,
  `seller_signed_at` timestamp NULL DEFAULT NULL,
  `seller_signed_by` bigint(20) unsigned DEFAULT NULL,
  `signature_hash` char(64) DEFAULT NULL,
  `file_path` varchar(500) DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_contracts_number_unique` (`number`),
  KEY `trade_contracts_buyer_signed_by_foreign` (`buyer_signed_by`),
  KEY `trade_contracts_seller_signed_by_foreign` (`seller_signed_by`),
  KEY `trade_contracts_created_by_foreign` (`created_by`),
  KEY `trade_contracts_buyer_org_id_status_index` (`buyer_org_id`,`status`),
  KEY `trade_contracts_seller_org_id_status_index` (`seller_org_id`,`status`),
  KEY `trade_contracts_source_type_source_id_index` (`source_type`,`source_id`),
  CONSTRAINT `trade_contracts_buyer_org_id_foreign` FOREIGN KEY (`buyer_org_id`) REFERENCES `trade_organizations` (`id`),
  CONSTRAINT `trade_contracts_buyer_signed_by_foreign` FOREIGN KEY (`buyer_signed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_contracts_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_contracts_seller_org_id_foreign` FOREIGN KEY (`seller_org_id`) REFERENCES `trade_organizations` (`id`),
  CONSTRAINT `trade_contracts_seller_signed_by_foreign` FOREIGN KEY (`seller_signed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_trade_contracts_type` CHECK (`type` in ('sales','framework','g2g','tender_award')),
  CONSTRAINT `chk_trade_contracts_status` CHECK (`status` in ('draft','pending_signature','active','amended','completed','terminated'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_dispute_evidence`
--

DROP TABLE IF EXISTS `trade_dispute_evidence`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_dispute_evidence` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `dispute_id` bigint(20) unsigned NOT NULL,
  `uploaded_by` bigint(20) unsigned NOT NULL,
  `type` varchar(12) NOT NULL DEFAULT 'text',
  `body` text DEFAULT NULL,
  `file_path` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `trade_dispute_evidence_uploaded_by_foreign` (`uploaded_by`),
  KEY `trade_dispute_evidence_dispute_id_created_at_index` (`dispute_id`,`created_at`),
  CONSTRAINT `trade_dispute_evidence_dispute_id_foreign` FOREIGN KEY (`dispute_id`) REFERENCES `trade_disputes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `trade_dispute_evidence_uploaded_by_foreign` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`),
  CONSTRAINT `chk_trade_dispute_evidence_type` CHECK (`type` in ('text','photo','document'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_disputes`
--

DROP TABLE IF EXISTS `trade_disputes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_disputes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `opened_by_user_id` bigint(20) unsigned NOT NULL,
  `opened_by_org_id` bigint(20) unsigned DEFAULT NULL,
  `against_org_id` bigint(20) unsigned DEFAULT NULL,
  `reason_code` varchar(24) NOT NULL DEFAULT 'other',
  `description` longtext DEFAULT NULL,
  `claimed_amount` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(24) NOT NULL DEFAULT 'open',
  `resolution` varchar(24) DEFAULT NULL,
  `resolution_note` text DEFAULT NULL,
  `resolved_by` bigint(20) unsigned DEFAULT NULL,
  `resolved_at` timestamp NULL DEFAULT NULL,
  `escrow_frozen_at` timestamp NULL DEFAULT NULL,
  `sla_due_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `open_order_id` bigint(20) unsigned GENERATED ALWAYS AS (case when `status` in ('open','under_review','awaiting_seller','awaiting_buyer') then `order_id` end) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_trade_disputes_open_order` (`open_order_id`),
  KEY `trade_disputes_opened_by_user_id_foreign` (`opened_by_user_id`),
  KEY `trade_disputes_opened_by_org_id_foreign` (`opened_by_org_id`),
  KEY `trade_disputes_resolved_by_foreign` (`resolved_by`),
  KEY `trade_disputes_order_id_created_at_index` (`order_id`,`created_at`),
  KEY `trade_disputes_status_sla_due_at_index` (`status`,`sla_due_at`),
  KEY `trade_disputes_against_org_id_status_index` (`against_org_id`,`status`),
  CONSTRAINT `trade_disputes_against_org_id_foreign` FOREIGN KEY (`against_org_id`) REFERENCES `trade_organizations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_disputes_opened_by_org_id_foreign` FOREIGN KEY (`opened_by_org_id`) REFERENCES `trade_organizations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_disputes_opened_by_user_id_foreign` FOREIGN KEY (`opened_by_user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `trade_disputes_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `trade_orders` (`id`),
  CONSTRAINT `trade_disputes_resolved_by_foreign` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_trade_disputes_reason` CHECK (`reason_code` in ('quality','quantity','late_delivery','damage','not_as_described','payment','other')),
  CONSTRAINT `chk_trade_disputes_status` CHECK (`status` in ('open','under_review','awaiting_seller','awaiting_buyer','resolved_refund','resolved_release','resolved_split','closed','cancelled')),
  CONSTRAINT `chk_trade_disputes_resolution` CHECK (`resolution` is null or `resolution` in ('refund','release','split'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_documents`
--

DROP TABLE IF EXISTS `trade_documents`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_documents` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned DEFAULT NULL,
  `contract_id` bigint(20) unsigned DEFAULT NULL,
  `tender_id` bigint(20) unsigned DEFAULT NULL,
  `dispute_id` bigint(20) unsigned DEFAULT NULL,
  `organization_id` bigint(20) unsigned DEFAULT NULL,
  `uploaded_by` bigint(20) unsigned DEFAULT NULL,
  `type` varchar(32) NOT NULL DEFAULT 'other',
  `title` varchar(180) NOT NULL,
  `disk` varchar(40) NOT NULL DEFAULT 'private',
  `file_path` varchar(500) NOT NULL,
  `mime` varchar(120) DEFAULT NULL,
  `size_bytes` bigint(20) unsigned DEFAULT NULL,
  `checksum_sha256` char(64) DEFAULT NULL,
  `visibility` varchar(12) NOT NULL DEFAULT 'parties',
  `status` varchar(16) NOT NULL DEFAULT 'pending',
  `reviewed_by` bigint(20) unsigned DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `trade_documents_uploaded_by_foreign` (`uploaded_by`),
  KEY `trade_documents_reviewed_by_foreign` (`reviewed_by`),
  KEY `trade_documents_order_id_type_index` (`order_id`,`type`),
  KEY `trade_documents_contract_id_index` (`contract_id`),
  KEY `trade_documents_dispute_id_index` (`dispute_id`),
  KEY `trade_documents_organization_id_index` (`organization_id`),
  KEY `trade_documents_tender_id_index` (`tender_id`),
  CONSTRAINT `fk_trade_documents_tender` FOREIGN KEY (`tender_id`) REFERENCES `trade_tenders` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_documents_contract_id_foreign` FOREIGN KEY (`contract_id`) REFERENCES `trade_contracts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `trade_documents_dispute_id_foreign` FOREIGN KEY (`dispute_id`) REFERENCES `trade_disputes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `trade_documents_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `trade_orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `trade_documents_organization_id_foreign` FOREIGN KEY (`organization_id`) REFERENCES `trade_organizations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_documents_reviewed_by_foreign` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_documents_uploaded_by_foreign` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_trade_documents_visibility` CHECK (`visibility` in ('parties','buyer','seller','committee','admin')),
  CONSTRAINT `chk_trade_documents_status` CHECK (`status` in ('pending','approved','rejected','expired'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_escrow_entries`
--

DROP TABLE IF EXISTS `trade_escrow_entries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_escrow_entries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `hold_id` bigint(20) unsigned NOT NULL,
  `type` varchar(16) NOT NULL,
  `amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `settlement_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `milestone_id` bigint(20) unsigned DEFAULT NULL,
  `wallet_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `payment_id` bigint(20) unsigned DEFAULT NULL,
  `actor_user_id` bigint(20) unsigned DEFAULT NULL,
  `note` varchar(255) DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `trade_escrow_entries_milestone_id_foreign` (`milestone_id`),
  KEY `trade_escrow_entries_wallet_transaction_id_foreign` (`wallet_transaction_id`),
  KEY `trade_escrow_entries_payment_id_foreign` (`payment_id`),
  KEY `trade_escrow_entries_actor_user_id_foreign` (`actor_user_id`),
  KEY `trade_escrow_entries_hold_id_created_at_index` (`hold_id`,`created_at`),
  CONSTRAINT `trade_escrow_entries_actor_user_id_foreign` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_escrow_entries_hold_id_foreign` FOREIGN KEY (`hold_id`) REFERENCES `trade_escrow_holds` (`id`),
  CONSTRAINT `trade_escrow_entries_milestone_id_foreign` FOREIGN KEY (`milestone_id`) REFERENCES `trade_order_milestones` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_escrow_entries_payment_id_foreign` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_escrow_entries_wallet_transaction_id_foreign` FOREIGN KEY (`wallet_transaction_id`) REFERENCES `wallet_transactions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_trade_escrow_entries_type` CHECK (`type` in ('fund','release','refund','commission','adjustment'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_escrow_holds`
--

DROP TABLE IF EXISTS `trade_escrow_holds`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_escrow_holds` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'MMK',
  `currency_exponent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `released_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `refunded_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `settlement_currency` char(3) NOT NULL DEFAULT 'ATT',
  `settlement_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `commission_bps` smallint(5) unsigned NOT NULL DEFAULT 0,
  `commission_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `funding_payment_id` bigint(20) unsigned DEFAULT NULL,
  `funded_at` timestamp NULL DEFAULT NULL,
  `auto_release_at` timestamp NULL DEFAULT NULL,
  `frozen_at` timestamp NULL DEFAULT NULL,
  `freeze_reason` varchar(500) DEFAULT NULL,
  `closed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_escrow_holds_order_id_unique` (`order_id`),
  KEY `trade_escrow_holds_funding_payment_id_foreign` (`funding_payment_id`),
  KEY `trade_escrow_holds_status_auto_release_at_index` (`status`,`auto_release_at`),
  CONSTRAINT `trade_escrow_holds_funding_payment_id_foreign` FOREIGN KEY (`funding_payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_escrow_holds_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `trade_orders` (`id`),
  CONSTRAINT `chk_trade_escrow_holds_status` CHECK (`status` in ('pending','funded','partially_released','released','refunded','frozen')),
  CONSTRAINT `chk_trade_escrow_holds_totals` CHECK (`released_amount` + `refunded_amount` <= `amount`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_favorites`
--

DROP TABLE IF EXISTS `trade_favorites`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_favorites` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `favoritable_type` varchar(255) NOT NULL,
  `favoritable_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_favorites_unique` (`user_id`,`favoritable_type`,`favoritable_id`),
  KEY `trade_favorites_favoritable_type_favoritable_id_index` (`favoritable_type`,`favoritable_id`),
  CONSTRAINT `trade_favorites_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_fx_rates`
--

DROP TABLE IF EXISTS `trade_fx_rates`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_fx_rates` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `base_currency` char(3) NOT NULL,
  `quote_currency` char(3) NOT NULL,
  `rate` decimal(20,10) NOT NULL,
  `source` varchar(40) NOT NULL DEFAULT 'manual',
  `effective_at` datetime NOT NULL,
  `expires_at` datetime DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_trade_fx_rate` (`base_currency`,`quote_currency`,`effective_at`),
  KEY `trade_fx_rates_created_by_foreign` (`created_by`),
  CONSTRAINT `trade_fx_rates_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_trade_fx_pair` CHECK (`base_currency` <> `quote_currency`),
  CONSTRAINT `chk_trade_fx_rate` CHECK (`rate` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_g2g_agreements`
--

DROP TABLE IF EXISTS `trade_g2g_agreements`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_g2g_agreements` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(40) NOT NULL,
  `buyer_agency_org_id` bigint(20) unsigned NOT NULL,
  `seller_agency_org_id` bigint(20) unsigned NOT NULL,
  `title` varchar(200) NOT NULL,
  `description` longtext DEFAULT NULL,
  `currency` char(3) NOT NULL DEFAULT 'MMK',
  `currency_exponent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `ceiling_amount` bigint(20) unsigned NOT NULL,
  `consumed_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `starts_at` timestamp NULL DEFAULT NULL,
  `ends_at` timestamp NULL DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'draft',
  `version` smallint(5) unsigned NOT NULL DEFAULT 1,
  `supersedes_agreement_id` bigint(20) unsigned DEFAULT NULL,
  `contract_id` bigint(20) unsigned DEFAULT NULL,
  `created_by` bigint(20) unsigned NOT NULL,
  `buyer_approved_at` timestamp NULL DEFAULT NULL,
  `buyer_approved_by` bigint(20) unsigned DEFAULT NULL,
  `seller_approved_at` timestamp NULL DEFAULT NULL,
  `seller_approved_by` bigint(20) unsigned DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_g2g_agreements_number_unique` (`number`),
  KEY `trade_g2g_agreements_contract_id_foreign` (`contract_id`),
  KEY `trade_g2g_agreements_created_by_foreign` (`created_by`),
  KEY `trade_g2g_agreements_buyer_approved_by_foreign` (`buyer_approved_by`),
  KEY `trade_g2g_agreements_seller_approved_by_foreign` (`seller_approved_by`),
  KEY `idx_trade_g2g_buyer` (`buyer_agency_org_id`,`status`),
  KEY `idx_trade_g2g_seller` (`seller_agency_org_id`,`status`),
  KEY `fk_trade_g2g_supersedes` (`supersedes_agreement_id`),
  CONSTRAINT `fk_trade_g2g_supersedes` FOREIGN KEY (`supersedes_agreement_id`) REFERENCES `trade_g2g_agreements` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_g2g_agreements_buyer_agency_org_id_foreign` FOREIGN KEY (`buyer_agency_org_id`) REFERENCES `trade_organizations` (`id`),
  CONSTRAINT `trade_g2g_agreements_buyer_approved_by_foreign` FOREIGN KEY (`buyer_approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_g2g_agreements_contract_id_foreign` FOREIGN KEY (`contract_id`) REFERENCES `trade_contracts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_g2g_agreements_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `trade_g2g_agreements_seller_agency_org_id_foreign` FOREIGN KEY (`seller_agency_org_id`) REFERENCES `trade_organizations` (`id`),
  CONSTRAINT `trade_g2g_agreements_seller_approved_by_foreign` FOREIGN KEY (`seller_approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_trade_g2g_parties` CHECK (`buyer_agency_org_id` <> `seller_agency_org_id`),
  CONSTRAINT `chk_trade_g2g_status` CHECK (`status` in ('draft','active','suspended','expired','terminated')),
  CONSTRAINT `chk_trade_g2g_ceiling` CHECK (`consumed_amount` <= `ceiling_amount`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_inquiries`
--

DROP TABLE IF EXISTS `trade_inquiries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_inquiries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `trade_listing_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `message` text NOT NULL,
  `quantity` bigint(20) unsigned DEFAULT NULL,
  `offered_price` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `organization_id` bigint(20) unsigned DEFAULT NULL,
  `rfq_id` bigint(20) unsigned DEFAULT NULL,
  `quote_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_inquiries_trade_listing_id_user_id_unique` (`trade_listing_id`,`user_id`),
  KEY `trade_inquiries_user_id_created_at_index` (`user_id`,`created_at`),
  KEY `trade_inquiries_status_created_at_index` (`status`,`created_at`),
  KEY `trade_inquiries_organization_id_index` (`organization_id`),
  KEY `trade_inquiries_rfq_id_index` (`rfq_id`),
  KEY `trade_inquiries_quote_id_foreign` (`quote_id`),
  CONSTRAINT `trade_inquiries_organization_id_foreign` FOREIGN KEY (`organization_id`) REFERENCES `trade_organizations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_inquiries_quote_id_foreign` FOREIGN KEY (`quote_id`) REFERENCES `trade_quotes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_inquiries_rfq_id_foreign` FOREIGN KEY (`rfq_id`) REFERENCES `trade_rfqs` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_inquiries_trade_listing_id_foreign` FOREIGN KEY (`trade_listing_id`) REFERENCES `trade_listings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `trade_inquiries_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_inspection_providers`
--

DROP TABLE IF EXISTS `trade_inspection_providers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_inspection_providers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint(20) unsigned NOT NULL,
  `name` varchar(160) NOT NULL,
  `coverage` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`coverage`)),
  `base_fee` bigint(20) unsigned NOT NULL DEFAULT 0,
  `currency` char(3) NOT NULL DEFAULT 'MMK',
  `currency_exponent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_inspection_providers_organization_id_unique` (`organization_id`),
  KEY `trade_inspection_providers_created_by_foreign` (`created_by`),
  CONSTRAINT `trade_inspection_providers_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_inspection_providers_organization_id_foreign` FOREIGN KEY (`organization_id`) REFERENCES `trade_organizations` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_inspections`
--

DROP TABLE IF EXISTS `trade_inspections`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_inspections` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(40) NOT NULL,
  `order_id` bigint(20) unsigned NOT NULL,
  `provider_id` bigint(20) unsigned NOT NULL,
  `requested_by` bigint(20) unsigned NOT NULL,
  `scope` varchar(500) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'requested',
  `result` varchar(20) DEFAULT NULL,
  `fee` bigint(20) unsigned NOT NULL DEFAULT 0,
  `currency` char(3) NOT NULL DEFAULT 'MMK',
  `currency_exponent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `scheduled_at` datetime DEFAULT NULL,
  `started_at` datetime DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `report_document_id` bigint(20) unsigned DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_inspections_number_unique` (`number`),
  KEY `trade_inspections_requested_by_foreign` (`requested_by`),
  KEY `trade_inspections_report_document_id_foreign` (`report_document_id`),
  KEY `idx_trade_inspections_order` (`order_id`,`status`),
  KEY `idx_trade_inspections_provider` (`provider_id`,`status`),
  CONSTRAINT `trade_inspections_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `trade_orders` (`id`),
  CONSTRAINT `trade_inspections_provider_id_foreign` FOREIGN KEY (`provider_id`) REFERENCES `trade_inspection_providers` (`id`),
  CONSTRAINT `trade_inspections_report_document_id_foreign` FOREIGN KEY (`report_document_id`) REFERENCES `trade_documents` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_inspections_requested_by_foreign` FOREIGN KEY (`requested_by`) REFERENCES `users` (`id`),
  CONSTRAINT `chk_trade_inspections_status` CHECK (`status` in ('requested','scheduled','in_progress','passed','failed','cancelled')),
  CONSTRAINT `chk_trade_inspections_result` CHECK (`result` is null or `result` in ('pass','fail','conditional'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_listing_images`
--

DROP TABLE IF EXISTS `trade_listing_images`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_listing_images` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `trade_listing_id` bigint(20) unsigned NOT NULL,
  `path` varchar(500) NOT NULL,
  `position` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `trade_listing_images_trade_listing_id_position_index` (`trade_listing_id`,`position`),
  CONSTRAINT `trade_listing_images_trade_listing_id_foreign` FOREIGN KEY (`trade_listing_id`) REFERENCES `trade_listings` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_listings`
--

DROP TABLE IF EXISTS `trade_listings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_listings` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `title` varchar(180) NOT NULL,
  `slug` varchar(200) NOT NULL,
  `trade_type` varchar(20) NOT NULL DEFAULT 'marketplace',
  `intent` varchar(20) NOT NULL DEFAULT 'offer',
  `category` varchar(40) NOT NULL DEFAULT 'other',
  `description` text DEFAULT NULL,
  `quantity` bigint(20) unsigned DEFAULT NULL,
  `unit` varchar(30) DEFAULT NULL,
  `price` bigint(20) unsigned DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `min_order` bigint(20) unsigned DEFAULT NULL,
  `location` varchar(120) DEFAULT NULL,
  `contact_phone` varchar(40) DEFAULT NULL,
  `contact_email` varchar(160) DEFAULT NULL,
  `image_url` varchar(500) DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `views_count` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `organization_id` bigint(20) unsigned DEFAULT NULL,
  `trade_product_id` bigint(20) unsigned DEFAULT NULL,
  `allow_rfq` tinyint(1) NOT NULL DEFAULT 1,
  `visibility` varchar(16) NOT NULL DEFAULT 'public',
  `terms` text DEFAULT NULL,
  `lead_type` varchar(24) DEFAULT NULL,
  `converted_rfq_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_listings_slug_unique` (`slug`),
  KEY `trade_listings_status_trade_type_index` (`status`,`trade_type`),
  KEY `trade_listings_status_category_index` (`status`,`category`),
  KEY `trade_listings_status_is_featured_index` (`status`,`is_featured`),
  KEY `trade_listings_user_id_created_at_index` (`user_id`,`created_at`),
  KEY `trade_listings_organization_id_index` (`organization_id`),
  KEY `trade_listings_trade_product_id_index` (`trade_product_id`),
  KEY `trade_listings_lead_type_index` (`lead_type`),
  KEY `trade_listings_converted_rfq_id_foreign` (`converted_rfq_id`),
  CONSTRAINT `trade_listings_converted_rfq_id_foreign` FOREIGN KEY (`converted_rfq_id`) REFERENCES `trade_rfqs` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_listings_organization_id_foreign` FOREIGN KEY (`organization_id`) REFERENCES `trade_organizations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_listings_trade_product_id_foreign` FOREIGN KEY (`trade_product_id`) REFERENCES `trade_products` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_listings_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_trade_listings_visibility` CHECK (`visibility` in ('public','org_only'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_negotiation_offers`
--

DROP TABLE IF EXISTS `trade_negotiation_offers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_negotiation_offers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `negotiation_id` bigint(20) unsigned NOT NULL,
  `quote_id` bigint(20) unsigned DEFAULT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `organization_id` bigint(20) unsigned DEFAULT NULL,
  `side` varchar(8) NOT NULL,
  `type` varchar(20) NOT NULL DEFAULT 'counter_offer',
  `unit_price` bigint(20) unsigned DEFAULT NULL,
  `quantity` bigint(20) unsigned DEFAULT NULL,
  `delivery_days` smallint(5) unsigned DEFAULT NULL,
  `payment_terms` varchar(255) DEFAULT NULL,
  `incoterm` varchar(8) DEFAULT NULL,
  `currency` char(3) NOT NULL DEFAULT 'MMK',
  `currency_exponent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `total_amount` bigint(20) unsigned DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'pending',
  `responded_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `trade_negotiation_offers_quote_id_foreign` (`quote_id`),
  KEY `trade_negotiation_offers_user_id_foreign` (`user_id`),
  KEY `trade_negotiation_offers_organization_id_foreign` (`organization_id`),
  KEY `trade_negotiation_offers_negotiation_id_created_at_index` (`negotiation_id`,`created_at`),
  CONSTRAINT `trade_negotiation_offers_negotiation_id_foreign` FOREIGN KEY (`negotiation_id`) REFERENCES `trade_negotiations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `trade_negotiation_offers_organization_id_foreign` FOREIGN KEY (`organization_id`) REFERENCES `trade_organizations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_negotiation_offers_quote_id_foreign` FOREIGN KEY (`quote_id`) REFERENCES `trade_quotes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_negotiation_offers_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_negotiations`
--

DROP TABLE IF EXISTS `trade_negotiations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_negotiations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `rfq_id` bigint(20) unsigned NOT NULL,
  `quote_id` bigint(20) unsigned DEFAULT NULL,
  `buyer_org_id` bigint(20) unsigned DEFAULT NULL,
  `supplier_org_id` bigint(20) unsigned DEFAULT NULL,
  `conversation_id` bigint(20) unsigned DEFAULT NULL,
  `subject` varchar(20) NOT NULL DEFAULT 'price',
  `status` varchar(16) NOT NULL DEFAULT 'open',
  `opened_by` bigint(20) unsigned DEFAULT NULL,
  `last_offer_id` bigint(20) unsigned DEFAULT NULL,
  `accepted_offer_id` bigint(20) unsigned DEFAULT NULL,
  `opened_at` timestamp NULL DEFAULT NULL,
  `closed_at` timestamp NULL DEFAULT NULL,
  `closed_by` bigint(20) unsigned DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `trade_negotiations_conversation_id_foreign` (`conversation_id`),
  KEY `trade_negotiations_opened_by_foreign` (`opened_by`),
  KEY `trade_negotiations_closed_by_foreign` (`closed_by`),
  KEY `trade_negotiations_rfq_id_status_index` (`rfq_id`,`status`),
  KEY `trade_negotiations_quote_id_status_index` (`quote_id`,`status`),
  KEY `trade_negotiations_buyer_org_id_status_index` (`buyer_org_id`,`status`),
  KEY `trade_negotiations_supplier_org_id_status_index` (`supplier_org_id`,`status`),
  CONSTRAINT `trade_negotiations_buyer_org_id_foreign` FOREIGN KEY (`buyer_org_id`) REFERENCES `trade_organizations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_negotiations_closed_by_foreign` FOREIGN KEY (`closed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_negotiations_conversation_id_foreign` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_negotiations_opened_by_foreign` FOREIGN KEY (`opened_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_negotiations_quote_id_foreign` FOREIGN KEY (`quote_id`) REFERENCES `trade_quotes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_negotiations_rfq_id_foreign` FOREIGN KEY (`rfq_id`) REFERENCES `trade_rfqs` (`id`) ON DELETE CASCADE,
  CONSTRAINT `trade_negotiations_supplier_org_id_foreign` FOREIGN KEY (`supplier_org_id`) REFERENCES `trade_organizations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_trade_negotiations_status` CHECK (`status` in ('open','counter_offered','accepted','declined','closed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_order_items`
--

DROP TABLE IF EXISTS `trade_order_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_order_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned DEFAULT NULL,
  `quote_item_id` bigint(20) unsigned DEFAULT NULL,
  `line_no` smallint(5) unsigned NOT NULL DEFAULT 1,
  `name` varchar(180) NOT NULL,
  `sku` varchar(80) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `specs` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`specs`)),
  `quantity` bigint(20) unsigned NOT NULL,
  `unit` varchar(30) DEFAULT NULL,
  `unit_price` bigint(20) unsigned NOT NULL,
  `line_total` bigint(20) unsigned NOT NULL,
  `hs_code` varchar(20) DEFAULT NULL,
  `origin_country` char(2) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_order_items_order_id_line_no_unique` (`order_id`,`line_no`),
  KEY `trade_order_items_quote_item_id_foreign` (`quote_item_id`),
  KEY `trade_order_items_product_id_index` (`product_id`),
  CONSTRAINT `trade_order_items_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `trade_orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `trade_order_items_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `trade_products` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_order_items_quote_item_id_foreign` FOREIGN KEY (`quote_item_id`) REFERENCES `trade_quote_items` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_order_milestones`
--

DROP TABLE IF EXISTS `trade_order_milestones`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_order_milestones` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `sequence` smallint(5) unsigned NOT NULL DEFAULT 1,
  `milestone_key` varchar(20) NOT NULL DEFAULT 'custom',
  `title` varchar(180) NOT NULL,
  `percent_bps` smallint(5) unsigned NOT NULL DEFAULT 0,
  `amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `due_at` timestamp NULL DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'pending',
  `completed_at` timestamp NULL DEFAULT NULL,
  `completed_by` bigint(20) unsigned DEFAULT NULL,
  `evidence` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`evidence`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_order_milestones_order_id_sequence_unique` (`order_id`,`sequence`),
  KEY `trade_order_milestones_completed_by_foreign` (`completed_by`),
  KEY `trade_order_milestones_status_due_at_index` (`status`,`due_at`),
  CONSTRAINT `trade_order_milestones_completed_by_foreign` FOREIGN KEY (`completed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_order_milestones_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `trade_orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_trade_order_milestones_key` CHECK (`milestone_key` in ('deposit','sample','production','inspection','shipping','delivery','custom')),
  CONSTRAINT `chk_trade_order_milestones_status` CHECK (`status` in ('pending','due','completed','waived','overdue')),
  CONSTRAINT `chk_trade_order_milestones_percent` CHECK (`percent_bps` <= 10000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_orders`
--

DROP TABLE IF EXISTS `trade_orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_orders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(40) NOT NULL,
  `mode` varchar(8) NOT NULL DEFAULT 'b2b',
  `buyer_org_id` bigint(20) unsigned DEFAULT NULL,
  `seller_org_id` bigint(20) unsigned DEFAULT NULL,
  `buyer_user_id` bigint(20) unsigned NOT NULL,
  `seller_user_id` bigint(20) unsigned DEFAULT NULL,
  `source_type` varchar(16) NOT NULL DEFAULT 'manual',
  `source_id` bigint(20) unsigned DEFAULT NULL,
  `quote_id` bigint(20) unsigned DEFAULT NULL,
  `tender_id` bigint(20) unsigned DEFAULT NULL,
  `tender_bid_id` bigint(20) unsigned DEFAULT NULL,
  `g2g_agreement_id` bigint(20) unsigned DEFAULT NULL,
  `contract_id` bigint(20) unsigned DEFAULT NULL,
  `currency` char(3) NOT NULL DEFAULT 'MMK',
  `currency_exponent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `fx_rate` decimal(18,8) NOT NULL DEFAULT 1.00000000,
  `settlement_currency` char(3) NOT NULL DEFAULT 'ATT',
  `settlement_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `subtotal` bigint(20) unsigned NOT NULL DEFAULT 0,
  `shipping_fee` bigint(20) unsigned NOT NULL DEFAULT 0,
  `insurance_fee` bigint(20) unsigned NOT NULL DEFAULT 0,
  `inspection_fee` bigint(20) unsigned NOT NULL DEFAULT 0,
  `discount_total` bigint(20) unsigned NOT NULL DEFAULT 0,
  `total` bigint(20) unsigned NOT NULL DEFAULT 0,
  `deposit_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `balance_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `commission_bps` smallint(5) unsigned NOT NULL DEFAULT 0,
  `commission_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `incoterm` varchar(8) DEFAULT NULL,
  `payment_terms` varchar(255) DEFAULT NULL,
  `shipping_method` varchar(12) DEFAULT NULL,
  `destination_country` char(2) DEFAULT NULL,
  `destination_city` varchar(120) DEFAULT NULL,
  `destination_address` varchar(500) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending_approval',
  `payment_status` varchar(20) NOT NULL DEFAULT 'unpaid',
  `escrow_status` varchar(20) NOT NULL DEFAULT 'none',
  `requires_approval` tinyint(1) NOT NULL DEFAULT 0,
  `approved_at` timestamp NULL DEFAULT NULL,
  `approved_by` bigint(20) unsigned DEFAULT NULL,
  `placed_at` timestamp NULL DEFAULT NULL,
  `funded_at` timestamp NULL DEFAULT NULL,
  `processing_at` timestamp NULL DEFAULT NULL,
  `shipped_at` timestamp NULL DEFAULT NULL,
  `delivered_at` timestamp NULL DEFAULT NULL,
  `accepted_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `cancel_reason` varchar(500) DEFAULT NULL,
  `cancelled_by` bigint(20) unsigned DEFAULT NULL,
  `expected_ship_at` timestamp NULL DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `counterparty_approved_at` timestamp NULL DEFAULT NULL,
  `counterparty_approved_by` bigint(20) unsigned DEFAULT NULL,
  `grn_recorded_at` timestamp NULL DEFAULT NULL,
  `treasury_reference` varchar(120) DEFAULT NULL,
  `treasury_paid_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_orders_number_unique` (`number`),
  UNIQUE KEY `trade_orders_quote_id_unique` (`quote_id`),
  KEY `trade_orders_seller_user_id_foreign` (`seller_user_id`),
  KEY `trade_orders_contract_id_foreign` (`contract_id`),
  KEY `trade_orders_approved_by_foreign` (`approved_by`),
  KEY `trade_orders_cancelled_by_foreign` (`cancelled_by`),
  KEY `trade_orders_buyer_org_id_status_created_at_index` (`buyer_org_id`,`status`,`created_at`),
  KEY `trade_orders_seller_org_id_status_created_at_index` (`seller_org_id`,`status`,`created_at`),
  KEY `trade_orders_buyer_user_id_status_index` (`buyer_user_id`,`status`),
  KEY `trade_orders_status_created_at_index` (`status`,`created_at`),
  KEY `fk_trade_orders_counterparty_approver` (`counterparty_approved_by`),
  KEY `trade_orders_tender_id_index` (`tender_id`),
  KEY `trade_orders_tender_bid_id_index` (`tender_bid_id`),
  KEY `trade_orders_g2g_agreement_id_index` (`g2g_agreement_id`),
  CONSTRAINT `fk_trade_orders_counterparty_approver` FOREIGN KEY (`counterparty_approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_trade_orders_g2g_agreement` FOREIGN KEY (`g2g_agreement_id`) REFERENCES `trade_g2g_agreements` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_trade_orders_tender` FOREIGN KEY (`tender_id`) REFERENCES `trade_tenders` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_trade_orders_tender_bid` FOREIGN KEY (`tender_bid_id`) REFERENCES `trade_tender_bids` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_orders_approved_by_foreign` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_orders_buyer_org_id_foreign` FOREIGN KEY (`buyer_org_id`) REFERENCES `trade_organizations` (`id`),
  CONSTRAINT `trade_orders_buyer_user_id_foreign` FOREIGN KEY (`buyer_user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `trade_orders_cancelled_by_foreign` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_orders_contract_id_foreign` FOREIGN KEY (`contract_id`) REFERENCES `trade_contracts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_orders_quote_id_foreign` FOREIGN KEY (`quote_id`) REFERENCES `trade_quotes` (`id`),
  CONSTRAINT `trade_orders_seller_org_id_foreign` FOREIGN KEY (`seller_org_id`) REFERENCES `trade_organizations` (`id`),
  CONSTRAINT `trade_orders_seller_user_id_foreign` FOREIGN KEY (`seller_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_trade_orders_mode` CHECK (`mode` in ('b2c','b2b','g2b','g2g')),
  CONSTRAINT `chk_trade_orders_source` CHECK (`source_type` in ('product','listing','quote','tender','agreement','manual')),
  CONSTRAINT `chk_trade_orders_status` CHECK (`status` in ('pending_approval','pending_payment','funded','processing','ready_to_ship','shipped','delivered','accepted','completed','disputed','cancelled','refunded')),
  CONSTRAINT `chk_trade_orders_payment` CHECK (`payment_status` in ('unpaid','deposit_paid','funded','released','refunded','paid_external')),
  CONSTRAINT `chk_trade_orders_escrow` CHECK (`escrow_status` in ('none','funded','partially_released','released','frozen','refunded')),
  CONSTRAINT `chk_trade_orders_commission` CHECK (`commission_bps` <= 10000),
  CONSTRAINT `chk_trade_orders_totals` CHECK (`total` >= `discount_total`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_organization_members`
--

DROP TABLE IF EXISTS `trade_organization_members`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_organization_members` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `role` varchar(20) NOT NULL DEFAULT 'viewer',
  `title` varchar(120) DEFAULT NULL,
  `capabilities` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`capabilities`)),
  `status` varchar(16) NOT NULL DEFAULT 'invited',
  `invited_by` bigint(20) unsigned DEFAULT NULL,
  `invited_at` timestamp NULL DEFAULT NULL,
  `joined_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_organization_members_organization_id_user_id_unique` (`organization_id`,`user_id`),
  KEY `trade_organization_members_invited_by_foreign` (`invited_by`),
  KEY `trade_organization_members_user_id_status_index` (`user_id`,`status`),
  KEY `trade_organization_members_organization_id_role_index` (`organization_id`,`role`),
  CONSTRAINT `trade_organization_members_invited_by_foreign` FOREIGN KEY (`invited_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_organization_members_organization_id_foreign` FOREIGN KEY (`organization_id`) REFERENCES `trade_organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `trade_organization_members_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_trade_members_role` CHECK (`role` in ('owner','admin','sales','procurement','finance','approver','viewer'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_organizations`
--

DROP TABLE IF EXISTS `trade_organizations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_organizations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `kind` varchar(16) NOT NULL DEFAULT 'company',
  `name` varchar(180) NOT NULL,
  `legal_name` varchar(255) DEFAULT NULL,
  `slug` varchar(200) NOT NULL,
  `country_code` char(2) NOT NULL DEFAULT 'MM',
  `registration_no` varchar(80) DEFAULT NULL,
  `tax_id` varchar(80) DEFAULT NULL,
  `trade_license_no` varchar(80) DEFAULT NULL,
  `gov_agency_code` varchar(40) DEFAULT NULL,
  `gov_level` varchar(20) DEFAULT NULL,
  `established_year` smallint(5) unsigned DEFAULT NULL,
  `website` varchar(255) DEFAULT NULL,
  `logo_url` varchar(500) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `address` varchar(255) DEFAULT NULL,
  `city` varchar(120) DEFAULT NULL,
  `region` varchar(120) DEFAULT NULL,
  `postal_code` varchar(20) DEFAULT NULL,
  `contact_name` varchar(120) DEFAULT NULL,
  `contact_phone` varchar(40) DEFAULT NULL,
  `contact_email` varchar(160) DEFAULT NULL,
  `employee_count_band` varchar(20) DEFAULT NULL,
  `annual_revenue_band` varchar(20) DEFAULT NULL,
  `verification_status` varchar(20) NOT NULL DEFAULT 'unverified',
  `verified_at` timestamp NULL DEFAULT NULL,
  `verification_expires_at` timestamp NULL DEFAULT NULL,
  `tier` varchar(20) NOT NULL DEFAULT 'standard',
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `commission_bps_override` smallint(5) unsigned DEFAULT NULL,
  `require_order_approval` tinyint(1) NOT NULL DEFAULT 0,
  `rating_avg` decimal(3,2) NOT NULL DEFAULT 0.00,
  `rating_count` int(10) unsigned NOT NULL DEFAULT 0,
  `orders_count` int(10) unsigned NOT NULL DEFAULT 0,
  `response_rate_bps` smallint(5) unsigned DEFAULT NULL,
  `business_id` bigint(20) unsigned DEFAULT NULL,
  `vendor_id` bigint(20) unsigned DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_organizations_slug_unique` (`slug`),
  KEY `trade_organizations_business_id_foreign` (`business_id`),
  KEY `trade_organizations_vendor_id_foreign` (`vendor_id`),
  KEY `trade_organizations_created_by_foreign` (`created_by`),
  KEY `trade_organizations_kind_verification_status_index` (`kind`,`verification_status`),
  KEY `trade_organizations_country_code_index` (`country_code`),
  KEY `trade_organizations_tier_rating_avg_index` (`tier`,`rating_avg`),
  CONSTRAINT `trade_organizations_business_id_foreign` FOREIGN KEY (`business_id`) REFERENCES `businesses` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_organizations_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_organizations_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_trade_org_kind` CHECK (`kind` in ('company','government','ngo','individual')),
  CONSTRAINT `chk_trade_org_verification` CHECK (`verification_status` in ('unverified','pending','verified','rejected','expired','suspended')),
  CONSTRAINT `chk_trade_org_status` CHECK (`status` in ('active','suspended','closed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_product_tiers`
--

DROP TABLE IF EXISTS `trade_product_tiers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_product_tiers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint(20) unsigned NOT NULL,
  `min_qty` bigint(20) unsigned NOT NULL,
  `max_qty` bigint(20) unsigned DEFAULT NULL,
  `unit_price` bigint(20) unsigned NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'MMK',
  `currency_exponent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_product_tiers_product_id_min_qty_unique` (`product_id`,`min_qty`),
  KEY `trade_product_tiers_product_id_unit_price_index` (`product_id`,`unit_price`),
  CONSTRAINT `trade_product_tiers_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `trade_products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_products`
--

DROP TABLE IF EXISTS `trade_products`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_products` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint(20) unsigned NOT NULL,
  `shop_product_id` bigint(20) unsigned DEFAULT NULL,
  `item_id` bigint(20) unsigned DEFAULT NULL,
  `trade_category_id` bigint(20) unsigned DEFAULT NULL,
  `title` varchar(180) NOT NULL,
  `slug` varchar(200) NOT NULL,
  `category` varchar(40) NOT NULL DEFAULT 'other',
  `description` text DEFAULT NULL,
  `unit` varchar(30) DEFAULT NULL,
  `moq` bigint(20) unsigned DEFAULT NULL,
  `currency` char(3) NOT NULL DEFAULT 'MMK',
  `currency_exponent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `price_min` bigint(20) unsigned DEFAULT NULL,
  `price_max` bigint(20) unsigned DEFAULT NULL,
  `lead_time_days` smallint(5) unsigned DEFAULT NULL,
  `incoterms` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`incoterms`)),
  `hs_code` varchar(20) DEFAULT NULL,
  `origin_country` char(2) DEFAULT NULL,
  `port_of_loading` varchar(120) DEFAULT NULL,
  `packaging` varchar(255) DEFAULT NULL,
  `attributes` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`attributes`)),
  `images` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`images`)),
  `certifications` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`certifications`)),
  `sample_available` tinyint(1) NOT NULL DEFAULT 0,
  `sample_price` bigint(20) unsigned DEFAULT NULL,
  `channel` varchar(8) NOT NULL DEFAULT 'both',
  `status` varchar(16) NOT NULL DEFAULT 'draft',
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `views_count` int(10) unsigned NOT NULL DEFAULT 0,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_products_slug_unique` (`slug`),
  KEY `trade_products_shop_product_id_foreign` (`shop_product_id`),
  KEY `trade_products_trade_category_id_foreign` (`trade_category_id`),
  KEY `trade_products_created_by_foreign` (`created_by`),
  KEY `trade_products_organization_id_status_index` (`organization_id`,`status`),
  KEY `trade_products_category_status_index` (`category`,`status`),
  KEY `trade_products_status_price_min_index` (`status`,`price_min`),
  KEY `trade_products_status_is_featured_index` (`status`,`is_featured`),
  KEY `trade_products_item_id_index` (`item_id`),
  CONSTRAINT `trade_products_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_products_item_id_foreign` FOREIGN KEY (`item_id`) REFERENCES `market_price_items` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_products_organization_id_foreign` FOREIGN KEY (`organization_id`) REFERENCES `trade_organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `trade_products_shop_product_id_foreign` FOREIGN KEY (`shop_product_id`) REFERENCES `products` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_products_trade_category_id_foreign` FOREIGN KEY (`trade_category_id`) REFERENCES `trade_categories` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_trade_products_channel` CHECK (`channel` in ('b2c','b2b','both')),
  CONSTRAINT `chk_trade_products_status` CHECK (`status` in ('draft','active','paused','archived')),
  CONSTRAINT `chk_trade_products_price` CHECK (`price_min` is null or `price_max` is null or `price_max` >= `price_min`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_quote_items`
--

DROP TABLE IF EXISTS `trade_quote_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_quote_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `quote_id` bigint(20) unsigned NOT NULL,
  `rfq_item_id` bigint(20) unsigned DEFAULT NULL,
  `line_no` smallint(5) unsigned NOT NULL DEFAULT 1,
  `name` varchar(180) NOT NULL,
  `description` text DEFAULT NULL,
  `quantity` bigint(20) unsigned NOT NULL,
  `unit` varchar(30) DEFAULT NULL,
  `unit_price` bigint(20) unsigned NOT NULL,
  `line_total` bigint(20) unsigned NOT NULL,
  `specs` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`specs`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_quote_items_quote_id_line_no_unique` (`quote_id`,`line_no`),
  KEY `trade_quote_items_rfq_item_id_foreign` (`rfq_item_id`),
  CONSTRAINT `trade_quote_items_quote_id_foreign` FOREIGN KEY (`quote_id`) REFERENCES `trade_quotes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `trade_quote_items_rfq_item_id_foreign` FOREIGN KEY (`rfq_item_id`) REFERENCES `trade_rfq_items` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_quotes`
--

DROP TABLE IF EXISTS `trade_quotes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_quotes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `rfq_id` bigint(20) unsigned NOT NULL,
  `supplier_org_id` bigint(20) unsigned NOT NULL,
  `created_by` bigint(20) unsigned NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'MMK',
  `currency_exponent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `incoterm` varchar(8) DEFAULT NULL,
  `subtotal` bigint(20) unsigned NOT NULL DEFAULT 0,
  `shipping_cost` bigint(20) unsigned NOT NULL DEFAULT 0,
  `total_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `lead_time_days` smallint(5) unsigned DEFAULT NULL,
  `valid_until` timestamp NULL DEFAULT NULL,
  `payment_terms` varchar(255) DEFAULT NULL,
  `sample_available` tinyint(1) NOT NULL DEFAULT 0,
  `notes` text DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'draft',
  `supersedes_quote_id` bigint(20) unsigned DEFAULT NULL,
  `conversation_id` bigint(20) unsigned DEFAULT NULL,
  `sent_at` timestamp NULL DEFAULT NULL,
  `accepted_at` timestamp NULL DEFAULT NULL,
  `accepted_by` bigint(20) unsigned DEFAULT NULL,
  `rejected_at` timestamp NULL DEFAULT NULL,
  `rejection_reason` varchar(255) DEFAULT NULL,
  `withdrawn_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `accepted_rfq_id` bigint(20) unsigned GENERATED ALWAYS AS (case when `status` = 'accepted' then `rfq_id` end) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_trade_quotes_accepted_rfq` (`accepted_rfq_id`),
  KEY `trade_quotes_created_by_foreign` (`created_by`),
  KEY `trade_quotes_supersedes_quote_id_foreign` (`supersedes_quote_id`),
  KEY `trade_quotes_conversation_id_foreign` (`conversation_id`),
  KEY `trade_quotes_accepted_by_foreign` (`accepted_by`),
  KEY `trade_quotes_rfq_id_status_index` (`rfq_id`,`status`),
  KEY `trade_quotes_supplier_org_id_status_index` (`supplier_org_id`,`status`),
  KEY `trade_quotes_status_valid_until_index` (`status`,`valid_until`),
  CONSTRAINT `trade_quotes_accepted_by_foreign` FOREIGN KEY (`accepted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_quotes_conversation_id_foreign` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_quotes_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `trade_quotes_rfq_id_foreign` FOREIGN KEY (`rfq_id`) REFERENCES `trade_rfqs` (`id`) ON DELETE CASCADE,
  CONSTRAINT `trade_quotes_supersedes_quote_id_foreign` FOREIGN KEY (`supersedes_quote_id`) REFERENCES `trade_quotes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_quotes_supplier_org_id_foreign` FOREIGN KEY (`supplier_org_id`) REFERENCES `trade_organizations` (`id`),
  CONSTRAINT `chk_trade_quotes_status` CHECK (`status` in ('draft','sent','revised','accepted','rejected','withdrawn','expired'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_reviews`
--

DROP TABLE IF EXISTS `trade_reviews`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_reviews` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `reviewer_user_id` bigint(20) unsigned NOT NULL,
  `reviewer_org_id` bigint(20) unsigned DEFAULT NULL,
  `reviewee_org_id` bigint(20) unsigned NOT NULL,
  `rating` tinyint(3) unsigned NOT NULL,
  `quality_rating` tinyint(3) unsigned DEFAULT NULL,
  `communication_rating` tinyint(3) unsigned DEFAULT NULL,
  `shipping_rating` tinyint(3) unsigned DEFAULT NULL,
  `service_rating` tinyint(3) unsigned DEFAULT NULL,
  `body` text DEFAULT NULL,
  `reply_body` text DEFAULT NULL,
  `replied_by` bigint(20) unsigned DEFAULT NULL,
  `replied_at` timestamp NULL DEFAULT NULL,
  `is_hidden` tinyint(1) NOT NULL DEFAULT 0,
  `hidden_reason` varchar(255) DEFAULT NULL,
  `hidden_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_reviews_order_id_reviewer_user_id_unique` (`order_id`,`reviewer_user_id`),
  KEY `trade_reviews_reviewer_user_id_foreign` (`reviewer_user_id`),
  KEY `trade_reviews_reviewer_org_id_foreign` (`reviewer_org_id`),
  KEY `trade_reviews_replied_by_foreign` (`replied_by`),
  KEY `trade_reviews_hidden_by_foreign` (`hidden_by`),
  KEY `trade_reviews_reviewee_org_id_is_hidden_created_at_index` (`reviewee_org_id`,`is_hidden`,`created_at`),
  CONSTRAINT `trade_reviews_hidden_by_foreign` FOREIGN KEY (`hidden_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_reviews_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `trade_orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `trade_reviews_replied_by_foreign` FOREIGN KEY (`replied_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_reviews_reviewee_org_id_foreign` FOREIGN KEY (`reviewee_org_id`) REFERENCES `trade_organizations` (`id`),
  CONSTRAINT `trade_reviews_reviewer_org_id_foreign` FOREIGN KEY (`reviewer_org_id`) REFERENCES `trade_organizations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_reviews_reviewer_user_id_foreign` FOREIGN KEY (`reviewer_user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `chk_trade_reviews_rating` CHECK (`rating` between 1 and 5),
  CONSTRAINT `chk_trade_reviews_quality` CHECK (`quality_rating` is null or `quality_rating` between 1 and 5),
  CONSTRAINT `chk_trade_reviews_communication` CHECK (`communication_rating` is null or `communication_rating` between 1 and 5),
  CONSTRAINT `chk_trade_reviews_shipping` CHECK (`shipping_rating` is null or `shipping_rating` between 1 and 5),
  CONSTRAINT `chk_trade_reviews_service` CHECK (`service_rating` is null or `service_rating` between 1 and 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_rfq_invites`
--

DROP TABLE IF EXISTS `trade_rfq_invites`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_rfq_invites` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `rfq_id` bigint(20) unsigned NOT NULL,
  `supplier_org_id` bigint(20) unsigned NOT NULL,
  `invited_by` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'invited',
  `responded_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_rfq_invites_rfq_id_supplier_org_id_unique` (`rfq_id`,`supplier_org_id`),
  KEY `trade_rfq_invites_invited_by_foreign` (`invited_by`),
  KEY `trade_rfq_invites_supplier_org_id_status_index` (`supplier_org_id`,`status`),
  CONSTRAINT `trade_rfq_invites_invited_by_foreign` FOREIGN KEY (`invited_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_rfq_invites_rfq_id_foreign` FOREIGN KEY (`rfq_id`) REFERENCES `trade_rfqs` (`id`) ON DELETE CASCADE,
  CONSTRAINT `trade_rfq_invites_supplier_org_id_foreign` FOREIGN KEY (`supplier_org_id`) REFERENCES `trade_organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_rfq_items`
--

DROP TABLE IF EXISTS `trade_rfq_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_rfq_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `rfq_id` bigint(20) unsigned NOT NULL,
  `line_no` smallint(5) unsigned NOT NULL DEFAULT 1,
  `name` varchar(180) NOT NULL,
  `description` text DEFAULT NULL,
  `quantity` bigint(20) unsigned NOT NULL,
  `unit` varchar(30) DEFAULT NULL,
  `target_unit_price` bigint(20) unsigned DEFAULT NULL,
  `specs` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`specs`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_rfq_items_rfq_id_line_no_unique` (`rfq_id`,`line_no`),
  CONSTRAINT `trade_rfq_items_rfq_id_foreign` FOREIGN KEY (`rfq_id`) REFERENCES `trade_rfqs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_rfqs`
--

DROP TABLE IF EXISTS `trade_rfqs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_rfqs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `buyer_org_id` bigint(20) unsigned DEFAULT NULL,
  `buyer_user_id` bigint(20) unsigned NOT NULL,
  `trade_category_id` bigint(20) unsigned DEFAULT NULL,
  `title` varchar(180) NOT NULL,
  `description` text DEFAULT NULL,
  `category` varchar(40) NOT NULL DEFAULT 'other',
  `currency` char(3) NOT NULL DEFAULT 'MMK',
  `currency_exponent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `destination_country` char(2) DEFAULT NULL,
  `destination_city` varchar(120) DEFAULT NULL,
  `incoterm` varchar(8) DEFAULT NULL,
  `required_certifications` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`required_certifications`)),
  `sample_required` tinyint(1) NOT NULL DEFAULT 0,
  `required_lead_days` smallint(5) unsigned DEFAULT NULL,
  `visibility` varchar(12) NOT NULL DEFAULT 'public',
  `deadline_at` timestamp NULL DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'draft',
  `awarded_quote_id` bigint(20) unsigned DEFAULT NULL,
  `conversation_id` bigint(20) unsigned DEFAULT NULL,
  `source_listing_id` bigint(20) unsigned DEFAULT NULL,
  `closed_at` timestamp NULL DEFAULT NULL,
  `closed_by` bigint(20) unsigned DEFAULT NULL,
  `close_reason` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `trade_rfqs_buyer_user_id_foreign` (`buyer_user_id`),
  KEY `trade_rfqs_trade_category_id_foreign` (`trade_category_id`),
  KEY `trade_rfqs_conversation_id_foreign` (`conversation_id`),
  KEY `trade_rfqs_source_listing_id_foreign` (`source_listing_id`),
  KEY `trade_rfqs_closed_by_foreign` (`closed_by`),
  KEY `trade_rfqs_buyer_org_id_status_index` (`buyer_org_id`,`status`),
  KEY `trade_rfqs_visibility_status_deadline_at_index` (`visibility`,`status`,`deadline_at`),
  KEY `trade_rfqs_category_status_index` (`category`,`status`),
  KEY `fk_trade_rfqs_awarded_quote` (`awarded_quote_id`),
  CONSTRAINT `fk_trade_rfqs_awarded_quote` FOREIGN KEY (`awarded_quote_id`) REFERENCES `trade_quotes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_rfqs_buyer_org_id_foreign` FOREIGN KEY (`buyer_org_id`) REFERENCES `trade_organizations` (`id`),
  CONSTRAINT `trade_rfqs_buyer_user_id_foreign` FOREIGN KEY (`buyer_user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `trade_rfqs_closed_by_foreign` FOREIGN KEY (`closed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_rfqs_conversation_id_foreign` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_rfqs_source_listing_id_foreign` FOREIGN KEY (`source_listing_id`) REFERENCES `trade_listings` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_rfqs_trade_category_id_foreign` FOREIGN KEY (`trade_category_id`) REFERENCES `trade_categories` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_trade_rfqs_visibility` CHECK (`visibility` in ('public','invited')),
  CONSTRAINT `chk_trade_rfqs_status` CHECK (`status` in ('draft','open','quoting','under_review','negotiating','awarded','rejected','closed','expired','cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_risk_flags`
--

DROP TABLE IF EXISTS `trade_risk_flags`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_risk_flags` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `subject_type` varchar(120) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `organization_id` bigint(20) unsigned DEFAULT NULL,
  `signal` varchar(40) NOT NULL,
  `severity` varchar(12) NOT NULL DEFAULT 'low',
  `status` varchar(12) NOT NULL DEFAULT 'open',
  `details` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`details`)),
  `resolved_by` bigint(20) unsigned DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `resolution_note` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `trade_risk_flags_organization_id_foreign` (`organization_id`),
  KEY `trade_risk_flags_resolved_by_foreign` (`resolved_by`),
  KEY `idx_trade_risk_subject` (`subject_type`,`subject_id`,`status`),
  KEY `idx_trade_risk_queue` (`status`,`severity`),
  CONSTRAINT `trade_risk_flags_organization_id_foreign` FOREIGN KEY (`organization_id`) REFERENCES `trade_organizations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_risk_flags_resolved_by_foreign` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_trade_risk_severity` CHECK (`severity` in ('low','medium','high','critical')),
  CONSTRAINT `chk_trade_risk_status` CHECK (`status` in ('open','cleared','confirmed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_sample_requests`
--

DROP TABLE IF EXISTS `trade_sample_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_sample_requests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(40) NOT NULL,
  `buyer_org_id` bigint(20) unsigned NOT NULL,
  `supplier_org_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned DEFAULT NULL,
  `requested_by` bigint(20) unsigned NOT NULL,
  `title` varchar(200) NOT NULL,
  `quantity` bigint(20) unsigned NOT NULL,
  `unit` varchar(30) DEFAULT NULL,
  `sample_price` bigint(20) unsigned NOT NULL DEFAULT 0,
  `currency` char(3) NOT NULL DEFAULT 'MMK',
  `currency_exponent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'requested',
  `shipping_address` varchar(500) DEFAULT NULL,
  `carrier` varchar(80) DEFAULT NULL,
  `tracking_number` varchar(120) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `decided_by` bigint(20) unsigned DEFAULT NULL,
  `decision_note` varchar(500) DEFAULT NULL,
  `shipped_at` datetime DEFAULT NULL,
  `delivered_at` datetime DEFAULT NULL,
  `accepted_at` datetime DEFAULT NULL,
  `cancelled_at` datetime DEFAULT NULL,
  `cancel_reason` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_sample_requests_number_unique` (`number`),
  KEY `trade_sample_requests_product_id_foreign` (`product_id`),
  KEY `trade_sample_requests_requested_by_foreign` (`requested_by`),
  KEY `trade_sample_requests_decided_by_foreign` (`decided_by`),
  KEY `idx_trade_samples_buyer` (`buyer_org_id`,`status`),
  KEY `idx_trade_samples_supplier` (`supplier_org_id`,`status`),
  CONSTRAINT `trade_sample_requests_buyer_org_id_foreign` FOREIGN KEY (`buyer_org_id`) REFERENCES `trade_organizations` (`id`),
  CONSTRAINT `trade_sample_requests_decided_by_foreign` FOREIGN KEY (`decided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_sample_requests_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `trade_products` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_sample_requests_requested_by_foreign` FOREIGN KEY (`requested_by`) REFERENCES `users` (`id`),
  CONSTRAINT `trade_sample_requests_supplier_org_id_foreign` FOREIGN KEY (`supplier_org_id`) REFERENCES `trade_organizations` (`id`),
  CONSTRAINT `chk_trade_samples_status` CHECK (`status` in ('requested','approved','rejected','shipped','delivered','accepted','cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_sanctions_entries`
--

DROP TABLE IF EXISTS `trade_sanctions_entries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_sanctions_entries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(200) NOT NULL,
  `normalized_name` varchar(200) NOT NULL,
  `aliases` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`aliases`)),
  `country_code` char(2) DEFAULT NULL,
  `list_source` varchar(80) NOT NULL DEFAULT 'internal',
  `reference` varchar(120) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `trade_sanctions_entries_created_by_foreign` (`created_by`),
  KEY `idx_trade_sanctions_name` (`normalized_name`,`is_active`),
  KEY `idx_trade_sanctions_country` (`country_code`),
  CONSTRAINT `trade_sanctions_entries_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_screening_results`
--

DROP TABLE IF EXISTS `trade_screening_results`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_screening_results` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `subject_type` varchar(120) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `organization_id` bigint(20) unsigned DEFAULT NULL,
  `matched_entry_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'clear',
  `score` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `screened_by` bigint(20) unsigned DEFAULT NULL,
  `screened_at` datetime NOT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `trade_screening_results_matched_entry_id_foreign` (`matched_entry_id`),
  KEY `trade_screening_results_screened_by_foreign` (`screened_by`),
  KEY `idx_trade_screening_subject` (`subject_type`,`subject_id`),
  KEY `idx_trade_screening_org` (`organization_id`,`status`),
  CONSTRAINT `trade_screening_results_matched_entry_id_foreign` FOREIGN KEY (`matched_entry_id`) REFERENCES `trade_sanctions_entries` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_screening_results_organization_id_foreign` FOREIGN KEY (`organization_id`) REFERENCES `trade_organizations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_screening_results_screened_by_foreign` FOREIGN KEY (`screened_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_trade_screening_status` CHECK (`status` in ('clear','potential_match','confirmed','error'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_shipments`
--

DROP TABLE IF EXISTS `trade_shipments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_shipments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `carrier` varchar(120) DEFAULT NULL,
  `mode` varchar(12) NOT NULL DEFAULT 'land',
  `tracking_number` varchar(120) DEFAULT NULL,
  `booking_no` varchar(120) DEFAULT NULL,
  `container_no` varchar(120) DEFAULT NULL,
  `port_of_loading` varchar(120) DEFAULT NULL,
  `port_of_discharge` varchar(120) DEFAULT NULL,
  `etd` timestamp NULL DEFAULT NULL,
  `eta` timestamp NULL DEFAULT NULL,
  `actual_departure_at` timestamp NULL DEFAULT NULL,
  `actual_arrival_at` timestamp NULL DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'booked',
  `exception_note` varchar(500) DEFAULT NULL,
  `created_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `trade_shipments_created_by_foreign` (`created_by`),
  KEY `trade_shipments_order_id_status_index` (`order_id`,`status`),
  KEY `trade_shipments_tracking_number_index` (`tracking_number`),
  CONSTRAINT `trade_shipments_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_shipments_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `trade_orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_trade_shipments_mode` CHECK (`mode` in ('sea','air','land','rail','courier')),
  CONSTRAINT `chk_trade_shipments_status` CHECK (`status` in ('booked','in_transit','arrived','customs','delivered','exception'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_signature_requests`
--

DROP TABLE IF EXISTS `trade_signature_requests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_signature_requests` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `contract_id` bigint(20) unsigned NOT NULL,
  `provider` varchar(40) NOT NULL DEFAULT 'internal',
  `provider_reference` varchar(120) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `signer_org_id` bigint(20) unsigned NOT NULL,
  `signer_user_id` bigint(20) unsigned DEFAULT NULL,
  `document_hash` varchar(64) DEFAULT NULL,
  `request_payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`request_payload`)),
  `response_payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`response_payload`)),
  `signed_at` datetime DEFAULT NULL,
  `error_message` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_trade_signature_reference` (`provider`,`provider_reference`),
  KEY `trade_signature_requests_signer_org_id_foreign` (`signer_org_id`),
  KEY `trade_signature_requests_signer_user_id_foreign` (`signer_user_id`),
  KEY `idx_trade_signatures_contract` (`contract_id`,`status`),
  CONSTRAINT `trade_signature_requests_contract_id_foreign` FOREIGN KEY (`contract_id`) REFERENCES `trade_contracts` (`id`),
  CONSTRAINT `trade_signature_requests_signer_org_id_foreign` FOREIGN KEY (`signer_org_id`) REFERENCES `trade_organizations` (`id`),
  CONSTRAINT `trade_signature_requests_signer_user_id_foreign` FOREIGN KEY (`signer_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_trade_signatures_status` CHECK (`status` in ('pending','sent','signed','declined','failed','cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_supplier_profiles`
--

DROP TABLE IF EXISTS `trade_supplier_profiles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_supplier_profiles` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint(20) unsigned NOT NULL,
  `business_type` varchar(24) NOT NULL DEFAULT 'manufacturer',
  `year_established` smallint(5) unsigned DEFAULT NULL,
  `factory_area_sqm` int(10) unsigned DEFAULT NULL,
  `employee_count` int(10) unsigned DEFAULT NULL,
  `production_lines` smallint(5) unsigned DEFAULT NULL,
  `main_markets` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`main_markets`)),
  `certifications` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`certifications`)),
  `port_of_loading` varchar(120) DEFAULT NULL,
  `incoterms` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`incoterms`)),
  `payment_terms` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`payment_terms`)),
  `lead_time_days` smallint(5) unsigned DEFAULT NULL,
  `sample_available` tinyint(1) NOT NULL DEFAULT 0,
  `oem_odm` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`oem_odm`)),
  `capabilities` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_supplier_profiles_organization_id_unique` (`organization_id`),
  KEY `trade_supplier_profiles_business_type_index` (`business_type`),
  CONSTRAINT `trade_supplier_profiles_organization_id_foreign` FOREIGN KEY (`organization_id`) REFERENCES `trade_organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_trade_supplier_type` CHECK (`business_type` in ('manufacturer','wholesaler','distributor','exporter','importer','trading_company','agent','cooperative','service_provider','government_supplier'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_tender_bid_items`
--

DROP TABLE IF EXISTS `trade_tender_bid_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_tender_bid_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `bid_id` bigint(20) unsigned NOT NULL,
  `lot_id` bigint(20) unsigned NOT NULL,
  `quantity` bigint(20) unsigned NOT NULL,
  `unit_price` bigint(20) unsigned NOT NULL,
  `line_total` bigint(20) unsigned NOT NULL,
  `lead_time_days` smallint(5) unsigned DEFAULT NULL,
  `specs` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`specs`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_tender_bid_items_bid_id_lot_id_unique` (`bid_id`,`lot_id`),
  KEY `trade_tender_bid_items_lot_id_foreign` (`lot_id`),
  CONSTRAINT `trade_tender_bid_items_bid_id_foreign` FOREIGN KEY (`bid_id`) REFERENCES `trade_tender_bids` (`id`) ON DELETE CASCADE,
  CONSTRAINT `trade_tender_bid_items_lot_id_foreign` FOREIGN KEY (`lot_id`) REFERENCES `trade_tender_lots` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_tender_bids`
--

DROP TABLE IF EXISTS `trade_tender_bids`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_tender_bids` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `tender_id` bigint(20) unsigned NOT NULL,
  `supplier_org_id` bigint(20) unsigned NOT NULL,
  `submitted_by` bigint(20) unsigned NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'draft',
  `currency` char(3) NOT NULL DEFAULT 'MMK',
  `currency_exponent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `total_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `lead_time_days` smallint(5) unsigned DEFAULT NULL,
  `validity_days` smallint(5) unsigned DEFAULT NULL,
  `bid_bond_status` varchar(16) NOT NULL DEFAULT 'none',
  `technical_score` decimal(5,2) DEFAULT NULL,
  `financial_score` decimal(5,2) DEFAULT NULL,
  `total_score` decimal(5,2) DEFAULT NULL,
  `submitted_at` timestamp NULL DEFAULT NULL,
  `opened_at` timestamp NULL DEFAULT NULL,
  `withdrawn_at` timestamp NULL DEFAULT NULL,
  `withdraw_reason` varchar(255) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_tender_bids_tender_id_supplier_org_id_unique` (`tender_id`,`supplier_org_id`),
  KEY `trade_tender_bids_submitted_by_foreign` (`submitted_by`),
  KEY `trade_tender_bids_tender_id_status_index` (`tender_id`,`status`),
  KEY `trade_tender_bids_supplier_org_id_status_index` (`supplier_org_id`,`status`),
  CONSTRAINT `trade_tender_bids_submitted_by_foreign` FOREIGN KEY (`submitted_by`) REFERENCES `users` (`id`),
  CONSTRAINT `trade_tender_bids_supplier_org_id_foreign` FOREIGN KEY (`supplier_org_id`) REFERENCES `trade_organizations` (`id`),
  CONSTRAINT `trade_tender_bids_tender_id_foreign` FOREIGN KEY (`tender_id`) REFERENCES `trade_tenders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_trade_tender_bids_status` CHECK (`status` in ('draft','submitted','withdrawn','disqualified','shortlisted','won','lost')),
  CONSTRAINT `chk_trade_tender_bids_bond` CHECK (`bid_bond_status` in ('none','required','submitted','verified','refunded','forfeited'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_tender_clarifications`
--

DROP TABLE IF EXISTS `trade_tender_clarifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_tender_clarifications` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `tender_id` bigint(20) unsigned NOT NULL,
  `asked_by_user_id` bigint(20) unsigned DEFAULT NULL,
  `asked_by_org_id` bigint(20) unsigned DEFAULT NULL,
  `question` text NOT NULL,
  `answer` text DEFAULT NULL,
  `answered_by` bigint(20) unsigned DEFAULT NULL,
  `answered_at` timestamp NULL DEFAULT NULL,
  `is_public` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `trade_tender_clarifications_asked_by_user_id_foreign` (`asked_by_user_id`),
  KEY `trade_tender_clarifications_asked_by_org_id_foreign` (`asked_by_org_id`),
  KEY `trade_tender_clarifications_answered_by_foreign` (`answered_by`),
  KEY `trade_tender_clarifications_tender_id_created_at_index` (`tender_id`,`created_at`),
  CONSTRAINT `trade_tender_clarifications_answered_by_foreign` FOREIGN KEY (`answered_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_tender_clarifications_asked_by_org_id_foreign` FOREIGN KEY (`asked_by_org_id`) REFERENCES `trade_organizations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_tender_clarifications_asked_by_user_id_foreign` FOREIGN KEY (`asked_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_tender_clarifications_tender_id_foreign` FOREIGN KEY (`tender_id`) REFERENCES `trade_tenders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_tender_evaluations`
--

DROP TABLE IF EXISTS `trade_tender_evaluations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_tender_evaluations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `tender_id` bigint(20) unsigned NOT NULL,
  `bid_id` bigint(20) unsigned NOT NULL,
  `committee_user_id` bigint(20) unsigned NOT NULL,
  `technical_score` decimal(5,2) NOT NULL DEFAULT 0.00,
  `financial_score` decimal(5,2) DEFAULT NULL,
  `comments` text DEFAULT NULL,
  `conflict_declared` tinyint(1) NOT NULL DEFAULT 0,
  `submitted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_trade_tender_evaluations_member` (`bid_id`,`committee_user_id`),
  KEY `trade_tender_evaluations_committee_user_id_foreign` (`committee_user_id`),
  KEY `trade_tender_evaluations_tender_id_index` (`tender_id`),
  CONSTRAINT `trade_tender_evaluations_bid_id_foreign` FOREIGN KEY (`bid_id`) REFERENCES `trade_tender_bids` (`id`) ON DELETE CASCADE,
  CONSTRAINT `trade_tender_evaluations_committee_user_id_foreign` FOREIGN KEY (`committee_user_id`) REFERENCES `users` (`id`),
  CONSTRAINT `trade_tender_evaluations_tender_id_foreign` FOREIGN KEY (`tender_id`) REFERENCES `trade_tenders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_tender_lots`
--

DROP TABLE IF EXISTS `trade_tender_lots`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_tender_lots` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `tender_id` bigint(20) unsigned NOT NULL,
  `lot_no` smallint(5) unsigned NOT NULL,
  `title` varchar(180) NOT NULL,
  `description` text DEFAULT NULL,
  `quantity` bigint(20) unsigned NOT NULL,
  `unit` varchar(30) DEFAULT NULL,
  `budget` bigint(20) unsigned DEFAULT NULL,
  `specs` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`specs`)),
  `delivery_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_tender_lots_tender_id_lot_no_unique` (`tender_id`,`lot_no`),
  CONSTRAINT `trade_tender_lots_tender_id_foreign` FOREIGN KEY (`tender_id`) REFERENCES `trade_tenders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_tenders`
--

DROP TABLE IF EXISTS `trade_tenders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_tenders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(40) NOT NULL,
  `agency_org_id` bigint(20) unsigned NOT NULL,
  `created_by` bigint(20) unsigned NOT NULL,
  `title` varchar(200) NOT NULL,
  `description` longtext DEFAULT NULL,
  `method` varchar(12) NOT NULL DEFAULT 'open',
  `category` varchar(40) NOT NULL DEFAULT 'other',
  `budget` bigint(20) unsigned NOT NULL DEFAULT 0,
  `currency` char(3) NOT NULL DEFAULT 'MMK',
  `currency_exponent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `submission_deadline_at` datetime NOT NULL,
  `opening_at` datetime NOT NULL,
  `evaluation_deadline_at` timestamp NULL DEFAULT NULL,
  `evaluation_method` varchar(20) NOT NULL DEFAULT 'weighted_score',
  `evaluation_criteria` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`evaluation_criteria`)),
  `eligibility` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`eligibility`)),
  `requires_bid_bond` tinyint(1) NOT NULL DEFAULT 0,
  `bid_bond_amount` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'draft',
  `awarded_bid_id` bigint(20) unsigned DEFAULT NULL,
  `awarded_at` timestamp NULL DEFAULT NULL,
  `awarded_by` bigint(20) unsigned DEFAULT NULL,
  `published_at` timestamp NULL DEFAULT NULL,
  `published_by` bigint(20) unsigned DEFAULT NULL,
  `closed_at` timestamp NULL DEFAULT NULL,
  `opened_at` timestamp NULL DEFAULT NULL,
  `opened_by` bigint(20) unsigned DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `cancel_reason` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `trade_tenders_number_unique` (`number`),
  KEY `trade_tenders_created_by_foreign` (`created_by`),
  KEY `trade_tenders_awarded_by_foreign` (`awarded_by`),
  KEY `trade_tenders_published_by_foreign` (`published_by`),
  KEY `trade_tenders_opened_by_foreign` (`opened_by`),
  KEY `trade_tenders_agency_org_id_status_index` (`agency_org_id`,`status`),
  KEY `trade_tenders_status_submission_deadline_at_index` (`status`,`submission_deadline_at`),
  KEY `trade_tenders_category_status_index` (`category`,`status`),
  KEY `fk_trade_tenders_awarded_bid` (`awarded_bid_id`),
  CONSTRAINT `fk_trade_tenders_awarded_bid` FOREIGN KEY (`awarded_bid_id`) REFERENCES `trade_tender_bids` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_tenders_agency_org_id_foreign` FOREIGN KEY (`agency_org_id`) REFERENCES `trade_organizations` (`id`),
  CONSTRAINT `trade_tenders_awarded_by_foreign` FOREIGN KEY (`awarded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_tenders_created_by_foreign` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `trade_tenders_opened_by_foreign` FOREIGN KEY (`opened_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_tenders_published_by_foreign` FOREIGN KEY (`published_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_trade_tenders_method` CHECK (`method` in ('open','limited','direct')),
  CONSTRAINT `chk_trade_tenders_status` CHECK (`status` in ('draft','published','closed','evaluating','awarded','cancelled','failed')),
  CONSTRAINT `chk_trade_tenders_evaluation` CHECK (`evaluation_method` in ('lowest_price','weighted_score')),
  CONSTRAINT `chk_trade_tenders_dates` CHECK (`opening_at` >= `submission_deadline_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trade_verifications`
--

DROP TABLE IF EXISTS `trade_verifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trade_verifications` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `organization_id` bigint(20) unsigned NOT NULL,
  `level` varchar(20) NOT NULL DEFAULT 'business',
  `status` varchar(16) NOT NULL DEFAULT 'pending',
  `documents` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`documents`)),
  `submitted_by` bigint(20) unsigned DEFAULT NULL,
  `submitted_at` timestamp NULL DEFAULT NULL,
  `reviewed_by` bigint(20) unsigned DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `review_note` varchar(500) DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `trade_verifications_submitted_by_foreign` (`submitted_by`),
  KEY `trade_verifications_reviewed_by_foreign` (`reviewed_by`),
  KEY `trade_verifications_organization_id_status_index` (`organization_id`,`status`),
  KEY `trade_verifications_status_created_at_index` (`status`,`created_at`),
  CONSTRAINT `trade_verifications_organization_id_foreign` FOREIGN KEY (`organization_id`) REFERENCES `trade_organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `trade_verifications_reviewed_by_foreign` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trade_verifications_submitted_by_foreign` FOREIGN KEY (`submitted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `trip_alerts`
--

DROP TABLE IF EXISTS `trip_alerts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `trip_alerts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `ride_id` bigint(20) unsigned DEFAULT NULL,
  `transport` varchar(12) NOT NULL DEFAULT 'other',
  `context` varchar(24) NOT NULL DEFAULT 'travel',
  `audience` varchar(16) NOT NULL DEFAULT 'customer',
  `kind` varchar(20) NOT NULL DEFAULT 'arrival',
  `mover` varchar(16) NOT NULL DEFAULT 'self',
  `source_type` varchar(40) DEFAULT NULL,
  `source_id` bigint(20) unsigned DEFAULT NULL,
  `counterparty_user_id` bigint(20) unsigned DEFAULT NULL,
  `title` varchar(120) NOT NULL,
  `destination_label` varchar(160) NOT NULL,
  `destination_lat` decimal(10,7) NOT NULL,
  `destination_lng` decimal(10,7) NOT NULL,
  `radius_m` smallint(5) unsigned NOT NULL DEFAULT 500,
  `lead_m` smallint(5) unsigned NOT NULL DEFAULT 1500,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `approach_notified_at` timestamp NULL DEFAULT NULL,
  `arrived_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `last_distance_m` int(10) unsigned DEFAULT NULL,
  `last_observed_at` timestamp NULL DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `trip_alerts_user_id_status_index` (`user_id`,`status`),
  KEY `trip_alerts_ride_id_status_index` (`ride_id`,`status`),
  KEY `trip_alerts_status_expires_at_index` (`status`,`expires_at`),
  KEY `trip_alerts_context_status_index` (`context`,`status`),
  KEY `trip_alerts_source_type_source_id_index` (`source_type`,`source_id`),
  KEY `trip_alerts_audience_status_index` (`audience`,`status`),
  KEY `trip_alerts_counterparty_user_id_status_index` (`counterparty_user_id`,`status`),
  CONSTRAINT `trip_alerts_counterparty_user_id_foreign` FOREIGN KEY (`counterparty_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trip_alerts_ride_id_foreign` FOREIGN KEY (`ride_id`) REFERENCES `taxi_rides` (`id`) ON DELETE SET NULL,
  CONSTRAINT `trip_alerts_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `usage_records`
--

DROP TABLE IF EXISTS `usage_records`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `usage_records` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `app` varchar(40) NOT NULL,
  `key` varchar(60) NOT NULL,
  `period_start` date NOT NULL,
  `period_end` date NOT NULL,
  `quantity` bigint(20) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `usage_records_period_unique` (`workspace_id`,`app`,`key`,`period_start`),
  CONSTRAINT `usage_records_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `user_addresses`
--

DROP TABLE IF EXISTS `user_addresses`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `user_addresses` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `label` varchar(40) DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `phone` varchar(40) NOT NULL,
  `address` varchar(500) NOT NULL,
  `city` varchar(120) DEFAULT NULL,
  `region` varchar(120) DEFAULT NULL,
  `postal_code` varchar(20) DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `user_addresses_user_id_is_default_index` (`user_id`,`is_default`),
  CONSTRAINT `user_addresses_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `user_blocks`
--

DROP TABLE IF EXISTS `user_blocks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `user_blocks` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `blocker_id` bigint(20) unsigned NOT NULL,
  `blocked_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_blocks_blocker_id_blocked_id_unique` (`blocker_id`,`blocked_id`),
  KEY `user_blocks_blocked_id_index` (`blocked_id`),
  CONSTRAINT `user_blocks_blocked_id_foreign` FOREIGN KEY (`blocked_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `user_blocks_blocker_id_foreign` FOREIGN KEY (`blocker_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `user_notifications`
--

DROP TABLE IF EXISTS `user_notifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `user_notifications` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `type` varchar(60) NOT NULL,
  `title` varchar(160) NOT NULL,
  `body` varchar(500) DEFAULT NULL,
  `data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`data`)),
  `read_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `user_notifications_user_id_read_at_index` (`user_id`,`read_at`),
  KEY `user_notifications_user_id_id_index` (`user_id`,`id`),
  KEY `user_notifications_type_created_at_index` (`type`,`created_at`),
  KEY `user_notifications_user_type_read_index` (`user_id`,`type`,`read_at`),
  CONSTRAINT `user_notifications_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `users`
--

DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `users` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` text DEFAULT NULL,
  `phone` text DEFAULT NULL,
  `email` text DEFAULT NULL,
  `password` varchar(255) DEFAULT NULL,
  `wallet_pin_hash` varchar(255) DEFAULT NULL,
  `wallet_pin_set_at` timestamp NULL DEFAULT NULL,
  `is_admin` tinyint(1) NOT NULL DEFAULT 0,
  `username` text DEFAULT NULL,
  `account_type` varchar(24) NOT NULL DEFAULT 'normal',
  `is_simulated` tinyint(1) NOT NULL DEFAULT 0,
  `about` text DEFAULT NULL,
  `date_of_birth` text DEFAULT NULL,
  `gender` text DEFAULT NULL,
  `location` text DEFAULT NULL,
  `location_lat` text DEFAULT NULL,
  `location_lng` text DEFAULT NULL,
  `location_city` text DEFAULT NULL,
  `location_updated_at` timestamp NULL DEFAULT NULL,
  `website` text DEFAULT NULL,
  `avatar_url` varchar(255) DEFAULT NULL,
  `discoverable` tinyint(1) NOT NULL DEFAULT 1,
  `message_privacy` varchar(16) NOT NULL DEFAULT 'everyone',
  `call_privacy` varchar(16) NOT NULL DEFAULT 'everyone',
  `last_seen_visibility` varchar(16) NOT NULL DEFAULT 'everyone',
  `profile_photo_visibility` varchar(16) NOT NULL DEFAULT 'everyone',
  `location_privacy` varchar(16) NOT NULL DEFAULT 'everyone',
  `moments_visible_days` smallint(5) unsigned NOT NULL DEFAULT 0,
  `moments_seen_at` timestamp NULL DEFAULT NULL,
  `read_receipts` tinyint(1) NOT NULL DEFAULT 1,
  `push_notifications` tinyint(1) NOT NULL DEFAULT 1,
  `push_previews` tinyint(1) NOT NULL DEFAULT 1,
  `verified_at` timestamp NULL DEFAULT NULL,
  `last_seen_at` timestamp NULL DEFAULT NULL,
  `banned_at` timestamp NULL DEFAULT NULL,
  `deactivated_at` timestamp NULL DEFAULT NULL,
  `remember_token` varchar(100) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `phone_index` varchar(64) DEFAULT NULL,
  `username_index` varchar(64) DEFAULT NULL,
  `email_index` varchar(64) DEFAULT NULL,
  `name_index` varchar(64) DEFAULT NULL,
  `country_code` char(2) DEFAULT NULL,
  `city_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `users_phone_index_unique` (`phone_index`),
  UNIQUE KEY `users_username_index_unique` (`username_index`),
  UNIQUE KEY `users_email_index_unique` (`email_index`),
  KEY `users_name_index_index` (`name_index`),
  KEY `users_account_type_index` (`account_type`),
  KEY `users_country_code_index` (`country_code`),
  KEY `users_city_id_index` (`city_id`),
  KEY `users_is_simulated_created_at_index` (`is_simulated`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `vendor_orders`
--

DROP TABLE IF EXISTS `vendor_orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `vendor_orders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `vendor_id` bigint(20) unsigned DEFAULT NULL,
  `number` varchar(50) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `payment_status` varchar(20) NOT NULL DEFAULT 'unpaid',
  `payout_status` varchar(20) NOT NULL DEFAULT 'pending',
  `subtotal` bigint(20) NOT NULL DEFAULT 0,
  `discount_total` bigint(20) NOT NULL DEFAULT 0,
  `seller_discount` bigint(20) NOT NULL DEFAULT 0,
  `platform_discount` bigint(20) NOT NULL DEFAULT 0,
  `shipping_fee` bigint(20) NOT NULL DEFAULT 0,
  `total` bigint(20) NOT NULL DEFAULT 0,
  `commission_total` bigint(20) NOT NULL DEFAULT 0,
  `vendor_total` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `shipping` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shipping`)),
  `payout_release_at` timestamp NULL DEFAULT NULL,
  `payout_released_at` timestamp NULL DEFAULT NULL,
  `delivered_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `refunded_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `vendor_orders_number_unique` (`number`),
  UNIQUE KEY `vendor_orders_order_id_vendor_id_unique` (`order_id`,`vendor_id`),
  KEY `vendor_orders_vendor_id_status_index` (`vendor_id`,`status`),
  KEY `vendor_orders_payout_status_payout_release_at_index` (`payout_status`,`payout_release_at`),
  KEY `vendor_orders_created_at_status_index` (`created_at`,`status`),
  CONSTRAINT `vendor_orders_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `vendor_orders_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `vendor_shipments`
--

DROP TABLE IF EXISTS `vendor_shipments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `vendor_shipments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `vendor_id` bigint(20) unsigned NOT NULL,
  `vendor_order_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `carrier` varchar(80) DEFAULT NULL,
  `tracking_number` varchar(120) DEFAULT NULL,
  `note` varchar(500) DEFAULT NULL,
  `accepted_at` timestamp NULL DEFAULT NULL,
  `preparing_at` timestamp NULL DEFAULT NULL,
  `ready_at` timestamp NULL DEFAULT NULL,
  `rejected_at` timestamp NULL DEFAULT NULL,
  `rejection_reason` varchar(500) DEFAULT NULL,
  `shipped_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `vendor_shipments_order_id_vendor_id_unique` (`order_id`,`vendor_id`),
  KEY `vendor_shipments_vendor_id_status_index` (`vendor_id`,`status`),
  KEY `vendor_shipments_vendor_order_id_index` (`vendor_order_id`),
  CONSTRAINT `vendor_shipments_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `vendor_shipments_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `vendors` (`id`) ON DELETE CASCADE,
  CONSTRAINT `vendor_shipments_vendor_order_id_foreign` FOREIGN KEY (`vendor_order_id`) REFERENCES `vendor_orders` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `vendors`
--

DROP TABLE IF EXISTS `vendors`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `vendors` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `business_id` bigint(20) unsigned DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `slug` varchar(140) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `logo_url` varchar(500) DEFAULT NULL,
  `phone` varchar(40) DEFAULT NULL,
  `nrc_number` varchar(40) DEFAULT NULL,
  `nrc_image_path` varchar(255) DEFAULT NULL,
  `viber` varchar(40) DEFAULT NULL,
  `telegram` varchar(120) DEFAULT NULL,
  `facebook` varchar(255) DEFAULT NULL,
  `instagram` varchar(255) DEFAULT NULL,
  `tiktok` varchar(255) DEFAULT NULL,
  `website` varchar(255) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'active',
  `vendor_type` varchar(20) NOT NULL DEFAULT 'shop',
  `artist_genre` varchar(60) DEFAULT NULL,
  `accepts_orders` tinyint(1) NOT NULL DEFAULT 1,
  `preparation_minutes` smallint(5) unsigned NOT NULL DEFAULT 20,
  `min_order_amount` bigint(20) NOT NULL DEFAULT 0,
  `pickup_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `delivery_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `is_verified` tinyint(1) NOT NULL DEFAULT 0,
  `artist_verified_at` timestamp NULL DEFAULT NULL,
  `commission_rate` tinyint(3) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `address` varchar(255) DEFAULT NULL,
  `city` varchar(120) DEFAULT NULL,
  `payout_method` varchar(30) DEFAULT NULL,
  `payout_account_name` varchar(120) DEFAULT NULL,
  `payout_account_number` varchar(60) DEFAULT NULL,
  `shipping_fee` int(10) unsigned DEFAULT NULL,
  `free_shipping_threshold` int(10) unsigned DEFAULT NULL,
  `delivery_note` varchar(255) DEFAULT NULL,
  `cuisines` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`cuisines`)),
  `delivery_minutes` smallint(5) unsigned DEFAULT NULL,
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `seller_policy_accepted_at` timestamp NULL DEFAULT NULL,
  `application_submitted_at` timestamp NULL DEFAULT NULL,
  `application_note` varchar(500) DEFAULT NULL,
  `approved_at` timestamp NULL DEFAULT NULL,
  `rejected_at` timestamp NULL DEFAULT NULL,
  `registration_fee` bigint(20) unsigned NOT NULL DEFAULT 0,
  `registration_paid_at` timestamp NULL DEFAULT NULL,
  `registration_payment_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `vendors_user_id_unique` (`user_id`),
  UNIQUE KEY `vendors_slug_unique` (`slug`),
  KEY `vendors_status_index` (`status`),
  KEY `vendors_registration_payment_id_index` (`registration_payment_id`),
  KEY `vendors_business_id_foreign` (`business_id`),
  KEY `vendors_vendor_type_status_index` (`vendor_type`,`status`),
  KEY `vendors_featured_status_idx` (`is_featured`,`status`),
  KEY `vendors_vendor_type_artist_genre_index` (`vendor_type`,`artist_genre`),
  CONSTRAINT `vendors_business_id_foreign` FOREIGN KEY (`business_id`) REFERENCES `businesses` (`id`) ON DELETE SET NULL,
  CONSTRAINT `vendors_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `wallet_transactions`
--

DROP TABLE IF EXISTS `wallet_transactions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `wallet_transactions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `entry_group` varchar(26) DEFAULT NULL,
  `wallet_id` bigint(20) unsigned NOT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `counterparty_wallet_id` bigint(20) unsigned DEFAULT NULL,
  `type` varchar(10) NOT NULL,
  `reverses_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `reason` varchar(30) NOT NULL,
  `amount` bigint(20) NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'ATT',
  `balance_after` bigint(20) NOT NULL,
  `reference_type` varchar(255) DEFAULT NULL,
  `reference_id` bigint(20) unsigned DEFAULT NULL,
  `description` varchar(255) DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `wallet_transactions_entry_group_wallet_type_unique` (`entry_group`,`wallet_id`,`type`),
  KEY `wallet_transactions_reference_type_reference_id_index` (`reference_type`,`reference_id`),
  KEY `wallet_transactions_wallet_id_id_index` (`wallet_id`,`id`),
  KEY `wallet_transactions_user_id_created_at_index` (`user_id`,`created_at`),
  KEY `wallet_transactions_counterparty_wallet_id_foreign` (`counterparty_wallet_id`),
  KEY `wallet_transactions_entry_group_index` (`entry_group`),
  KEY `wallet_transactions_reverses_transaction_id_foreign` (`reverses_transaction_id`),
  CONSTRAINT `wallet_transactions_counterparty_wallet_id_foreign` FOREIGN KEY (`counterparty_wallet_id`) REFERENCES `wallets` (`id`) ON DELETE SET NULL,
  CONSTRAINT `wallet_transactions_reverses_transaction_id_foreign` FOREIGN KEY (`reverses_transaction_id`) REFERENCES `wallet_transactions` (`id`) ON DELETE SET NULL,
  CONSTRAINT `wallet_transactions_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `wallet_transactions_wallet_id_foreign` FOREIGN KEY (`wallet_id`) REFERENCES `wallets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `wallet_transfers`
--

DROP TABLE IF EXISTS `wallet_transfers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `wallet_transfers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(32) NOT NULL,
  `kind` varchar(16) NOT NULL DEFAULT 'transfer',
  `sender_id` bigint(20) unsigned NOT NULL,
  `recipient_id` bigint(20) unsigned NOT NULL,
  `amount` bigint(20) NOT NULL,
  `fee` bigint(20) NOT NULL DEFAULT 0,
  `note` varchar(100) DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'pending',
  `conversation_id` bigint(20) unsigned DEFAULT NULL,
  `message_id` bigint(20) unsigned DEFAULT NULL,
  `accepted_at` timestamp NULL DEFAULT NULL,
  `returned_at` timestamp NULL DEFAULT NULL,
  `expires_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `wallet_transfers_number_unique` (`number`),
  KEY `wallet_transfers_conversation_id_foreign` (`conversation_id`),
  KEY `wallet_transfers_message_id_foreign` (`message_id`),
  KEY `wallet_transfers_sender_id_id_index` (`sender_id`,`id`),
  KEY `wallet_transfers_recipient_id_status_index` (`recipient_id`,`status`),
  KEY `wallet_transfers_status_created_at_index` (`status`,`created_at`),
  CONSTRAINT `wallet_transfers_conversation_id_foreign` FOREIGN KEY (`conversation_id`) REFERENCES `conversations` (`id`) ON DELETE SET NULL,
  CONSTRAINT `wallet_transfers_message_id_foreign` FOREIGN KEY (`message_id`) REFERENCES `messages` (`id`) ON DELETE SET NULL,
  CONSTRAINT `wallet_transfers_recipient_id_foreign` FOREIGN KEY (`recipient_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `wallet_transfers_sender_id_foreign` FOREIGN KEY (`sender_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `wallet_withdrawals`
--

DROP TABLE IF EXISTS `wallet_withdrawals`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `wallet_withdrawals` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `number` varchar(32) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `payment_method_id` bigint(20) unsigned DEFAULT NULL,
  `amount` bigint(20) NOT NULL,
  `fee` bigint(20) NOT NULL DEFAULT 0,
  `net_amount` bigint(20) DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'succeeded',
  `gateway_reference` varchar(64) DEFAULT NULL,
  `failure_reason` varchar(255) DEFAULT NULL,
  `review_note` varchar(255) DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `reviewed_by` bigint(20) unsigned DEFAULT NULL,
  `processed_at` timestamp NULL DEFAULT NULL,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `wallet_withdrawals_number_unique` (`number`),
  KEY `wallet_withdrawals_payment_method_id_foreign` (`payment_method_id`),
  KEY `wallet_withdrawals_user_id_id_index` (`user_id`,`id`),
  KEY `wallet_withdrawals_reviewed_by_foreign` (`reviewed_by`),
  KEY `wallet_withdrawals_status_created_at_index` (`status`,`created_at`),
  CONSTRAINT `wallet_withdrawals_payment_method_id_foreign` FOREIGN KEY (`payment_method_id`) REFERENCES `payment_methods` (`id`) ON DELETE SET NULL,
  CONSTRAINT `wallet_withdrawals_reviewed_by_foreign` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `wallet_withdrawals_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `wallets`
--

DROP TABLE IF EXISTS `wallets`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `wallets` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `type` varchar(20) NOT NULL DEFAULT 'user',
  `code` varchar(40) DEFAULT NULL,
  `name` varchar(80) DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `balance` bigint(20) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'ATT',
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `restricted_at` timestamp NULL DEFAULT NULL,
  `restriction_reason` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `wallets_user_id_unique` (`user_id`),
  UNIQUE KEY `wallets_code_unique` (`code`),
  KEY `wallets_status_index` (`status`),
  CONSTRAINT `wallets_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `warehouse_slots`
--

DROP TABLE IF EXISTS `warehouse_slots`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `warehouse_slots` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `courier_partner_id` bigint(20) unsigned NOT NULL,
  `starts_at` datetime NOT NULL,
  `ends_at` datetime NOT NULL,
  `capacity` smallint(5) unsigned NOT NULL DEFAULT 10,
  `booked` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `warehouse_slots_courier_partner_id_starts_at_unique` (`courier_partner_id`,`starts_at`),
  KEY `warehouse_slots_starts_at_index` (`starts_at`),
  CONSTRAINT `warehouse_slots_courier_partner_id_foreign` FOREIGN KEY (`courier_partner_id`) REFERENCES `courier_partners` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `webhook_deliveries`
--

DROP TABLE IF EXISTS `webhook_deliveries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `webhook_deliveries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event` varchar(100) NOT NULL,
  `url` varchar(500) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `response_status` smallint(5) unsigned DEFAULT NULL,
  `error` varchar(500) DEFAULT NULL,
  `payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`payload`)),
  `delivered_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `endpoint_id` bigint(20) unsigned DEFAULT NULL,
  `workspace_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `webhook_deliveries_event_status_index` (`event`,`status`),
  KEY `webhook_deliveries_endpoint_index` (`endpoint_id`),
  KEY `webhook_deliveries_workspace_index` (`workspace_id`),
  CONSTRAINT `webhook_deliveries_endpoint_id_foreign` FOREIGN KEY (`endpoint_id`) REFERENCES `webhook_endpoints` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `webhook_endpoints`
--

DROP TABLE IF EXISTS `webhook_endpoints`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `webhook_endpoints` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `name` varchar(120) NOT NULL,
  `url` varchar(500) NOT NULL,
  `secret_hash` varchar(64) NOT NULL,
  `events` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`events`)),
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `webhook_endpoints_active_index` (`workspace_id`,`is_active`),
  CONSTRAINT `webhook_endpoints_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `wellness_appointments`
--

DROP TABLE IF EXISTS `wellness_appointments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `wellness_appointments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `reference` varchar(40) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `wellness_venue_id` bigint(20) unsigned NOT NULL,
  `wellness_service_id` bigint(20) unsigned NOT NULL,
  `provider_user_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'confirmed',
  `payment_status` varchar(20) NOT NULL DEFAULT 'paid',
  `appointment_date` date NOT NULL,
  `start_time` varchar(5) NOT NULL,
  `end_time` varchar(5) NOT NULL,
  `guest_name` varchar(120) NOT NULL,
  `guest_phone` varchar(30) DEFAULT NULL,
  `guest_email` varchar(190) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `price` bigint(20) unsigned NOT NULL,
  `service_fee` bigint(20) unsigned NOT NULL DEFAULT 0,
  `total` bigint(20) unsigned NOT NULL,
  `currency` varchar(3) NOT NULL,
  `refund_amount` bigint(20) unsigned NOT NULL DEFAULT 0,
  `cancelled_at` timestamp NULL DEFAULT NULL,
  `cancelled_by` bigint(20) unsigned DEFAULT NULL,
  `cancel_reason` varchar(300) DEFAULT NULL,
  `checked_in_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `settled_at` timestamp NULL DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`metadata`)),
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `wellness_appointments_reference_unique` (`reference`),
  KEY `wellness_appointments_cancelled_by_foreign` (`cancelled_by`),
  KEY `wellness_appointments_user_id_status_index` (`user_id`,`status`),
  KEY `wellness_appointments_wellness_venue_id_appointment_date_index` (`wellness_venue_id`,`appointment_date`),
  KEY `wellness_service_slot_index` (`wellness_service_id`,`appointment_date`,`start_time`),
  KEY `wellness_appointments_provider_user_id_status_index` (`provider_user_id`,`status`),
  CONSTRAINT `wellness_appointments_cancelled_by_foreign` FOREIGN KEY (`cancelled_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `wellness_appointments_provider_user_id_foreign` FOREIGN KEY (`provider_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `wellness_appointments_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `wellness_appointments_wellness_service_id_foreign` FOREIGN KEY (`wellness_service_id`) REFERENCES `wellness_services` (`id`) ON DELETE CASCADE,
  CONSTRAINT `wellness_appointments_wellness_venue_id_foreign` FOREIGN KEY (`wellness_venue_id`) REFERENCES `wellness_venues` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `wellness_services`
--

DROP TABLE IF EXISTS `wellness_services`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `wellness_services` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `wellness_venue_id` bigint(20) unsigned NOT NULL,
  `name` varchar(120) NOT NULL,
  `type` varchar(40) NOT NULL DEFAULT 'treatment',
  `description` text DEFAULT NULL,
  `duration_minutes` smallint(5) unsigned NOT NULL DEFAULT 60,
  `price` bigint(20) unsigned NOT NULL,
  `capacity` smallint(5) unsigned NOT NULL DEFAULT 1,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `position` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `wellness_services_wellness_venue_id_is_active_index` (`wellness_venue_id`,`is_active`),
  CONSTRAINT `wellness_services_wellness_venue_id_foreign` FOREIGN KEY (`wellness_venue_id`) REFERENCES `wellness_venues` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `wellness_venues`
--

DROP TABLE IF EXISTS `wellness_venues`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `wellness_venues` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(140) NOT NULL,
  `name` varchar(160) NOT NULL,
  `type` varchar(40) NOT NULL DEFAULT 'spa',
  `description` text DEFAULT NULL,
  `address` varchar(255) NOT NULL,
  `city` varchar(120) NOT NULL,
  `area` varchar(120) DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `latitude` decimal(10,7) DEFAULT NULL,
  `longitude` decimal(10,7) DEFAULT NULL,
  `images` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`images`)),
  `cover_image_url` varchar(500) DEFAULT NULL,
  `open_time` varchar(5) NOT NULL DEFAULT '08:00',
  `close_time` varchar(5) NOT NULL DEFAULT '20:00',
  `currency` varchar(3) NOT NULL DEFAULT 'MMK',
  `provider_user_id` bigint(20) unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `published_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `wellness_venues_slug_unique` (`slug`),
  KEY `wellness_venues_city_status_index` (`city`,`status`),
  KEY `wellness_venues_type_status_index` (`type`,`status`),
  KEY `wellness_venues_provider_user_id_status_index` (`provider_user_id`,`status`),
  CONSTRAINT `wellness_venues_provider_user_id_foreign` FOREIGN KEY (`provider_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `wishlist_items`
--

DROP TABLE IF EXISTS `wishlist_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `wishlist_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) unsigned NOT NULL,
  `product_id` bigint(20) unsigned NOT NULL,
  `product_variant_id` bigint(20) unsigned DEFAULT NULL,
  `variant_key` varchar(32) NOT NULL DEFAULT '',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `wishlist_user_product_variant_unique` (`user_id`,`product_id`,`variant_key`),
  KEY `wishlist_items_product_variant_id_foreign` (`product_variant_id`),
  KEY `wishlist_items_product_id_created_at_index` (`product_id`,`created_at`),
  CONSTRAINT `wishlist_items_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `wishlist_items_product_variant_id_foreign` FOREIGN KEY (`product_variant_id`) REFERENCES `product_variants` (`id`) ON DELETE SET NULL,
  CONSTRAINT `wishlist_items_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `workflow_run_logs`
--

DROP TABLE IF EXISTS `workflow_run_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `workflow_run_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `run_id` bigint(20) unsigned NOT NULL,
  `step_id` bigint(20) unsigned DEFAULT NULL,
  `step_type` varchar(12) DEFAULT NULL,
  `outcome` varchar(20) NOT NULL,
  `detail` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `workflow_run_logs_run_id_foreign` (`run_id`),
  KEY `workflow_run_logs_step_id_foreign` (`step_id`),
  CONSTRAINT `workflow_run_logs_run_id_foreign` FOREIGN KEY (`run_id`) REFERENCES `workflow_runs` (`id`) ON DELETE CASCADE,
  CONSTRAINT `workflow_run_logs_step_id_foreign` FOREIGN KEY (`step_id`) REFERENCES `workflow_steps` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `workflow_runs`
--

DROP TABLE IF EXISTS `workflow_runs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `workflow_runs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `workflow_id` bigint(20) unsigned NOT NULL,
  `subject_type` varchar(40) NOT NULL,
  `subject_id` bigint(20) unsigned NOT NULL,
  `fingerprint` varchar(64) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'running',
  `started_at` timestamp NULL DEFAULT NULL,
  `finished_at` timestamp NULL DEFAULT NULL,
  `error` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `workflow_runs_workflow_id_foreign` (`workflow_id`),
  KEY `workflow_runs_subject_index` (`workspace_id`,`workflow_id`,`subject_type`,`subject_id`),
  KEY `workflow_runs_fingerprint_index` (`fingerprint`),
  CONSTRAINT `workflow_runs_workflow_id_foreign` FOREIGN KEY (`workflow_id`) REFERENCES `workflows` (`id`) ON DELETE CASCADE,
  CONSTRAINT `workflow_runs_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `workflow_steps`
--

DROP TABLE IF EXISTS `workflow_steps`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `workflow_steps` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workflow_id` bigint(20) unsigned NOT NULL,
  `step_type` varchar(12) NOT NULL DEFAULT 'action',
  `position` int(10) unsigned NOT NULL DEFAULT 0,
  `name` varchar(80) DEFAULT NULL,
  `config` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`config`)),
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `workflow_steps_order_index` (`workflow_id`,`step_type`,`position`),
  CONSTRAINT `workflow_steps_workflow_id_foreign` FOREIGN KEY (`workflow_id`) REFERENCES `workflows` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Table structure for table `workflows`
--

DROP TABLE IF EXISTS `workflows`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `workflows` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workspace_id` bigint(20) unsigned NOT NULL,
  `app` varchar(40) NOT NULL,
  `subject_type` varchar(40) NOT NULL,
  `name` varchar(120) NOT NULL,
  `description` varchar(300) DEFAULT NULL,
  `version` int(10) unsigned NOT NULL DEFAULT 1,
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `created_by_member_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `workflows_version_unique` (`workspace_id`,`subject_type`,`name`,`version`),
  KEY `workflows_created_by_member_id_foreign` (`created_by_member_id`),
  KEY `workflows_lookup_index` (`workspace_id`,`subject_type`,`is_active`),
  CONSTRAINT `workflows_created_by_member_id_foreign` FOREIGN KEY (`created_by_member_id`) REFERENCES `suite_members` (`id`) ON DELETE SET NULL,
  CONSTRAINT `workflows_workspace_id_foreign` FOREIGN KEY (`workspace_id`) REFERENCES `suite_workspaces` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed
