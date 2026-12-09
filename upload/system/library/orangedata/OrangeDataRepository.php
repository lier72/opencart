<?php
/**
 * OrangeDataRepository
 *
 * Data access for the module's two tables (order_marking_code, product_marking), written against the raw
 * OpenCart DB object so it works in BOTH admin and catalog (event) contexts — unlike an OpenCart Model,
 * which is resolved per-application and would fatal when loaded from the wrong side.
 *
 * Scope: used by OrangeDataService (admin + catalog) and delegated to by the admin Model so there is a
 * single source of truth for these queries.
 */
class OrangeDataRepository {

    /** @var object OpenCart DB wrapper (query/escape/getLastId). */
    private $db;

    public function __construct($db) {
        $this->db = $db;
    }

    /** Creates the tables if absent (idempotent). Scope: module install + settings save. */
    public function install() {
        $this->db->query("
            CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "order_marking_code` (
              `marking_code_id`    int NOT NULL AUTO_INCREMENT,
              `order_id`           int NOT NULL,
              `order_product_id`   int NOT NULL,
              `product_id`         int NOT NULL DEFAULT '0',
              `unit_index`         int NOT NULL DEFAULT '0',
              `km_raw`             text,
              `km_base64`          text,
              `gtin`               varchar(20) NOT NULL DEFAULT '',
              `pg`                 int DEFAULT NULL,
              `is_sale_allowed`    tinyint(1) DEFAULT NULL,
              `status_code`        int DEFAULT NULL,
              `reason_code`        int DEFAULT NULL,
              `reason_text`        varchar(1024) NOT NULL DEFAULT '',
              `req_id`             varchar(64) NOT NULL DEFAULT '',
              `req_timestamp`      bigint DEFAULT NULL,
              `tag1265`            varchar(255) NOT NULL DEFAULT '',
              `is_checked_offline` tinyint(1) NOT NULL DEFAULT '0',
              `check_backend`      varchar(16) NOT NULL DEFAULT '',
              `response_json`      mediumtext,
              `document_id`        varchar(80) NOT NULL DEFAULT '',
              `fiscalized`         tinyint(1) NOT NULL DEFAULT '0',
              `checked_at`         datetime DEFAULT NULL,
              `date_added`         datetime NOT NULL,
              `date_modified`      datetime NOT NULL,
              PRIMARY KEY (`marking_code_id`),
              KEY `order_id` (`order_id`),
              KEY `order_product_id` (`order_product_id`),
              UNIQUE KEY `unit_unique` (`order_product_id`,`unit_index`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $this->db->query("
            CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "product_marking` (
              `product_id`       int NOT NULL,
              `is_marked`        tinyint(1) NOT NULL DEFAULT '0',
              `marking_group_id` int NOT NULL DEFAULT '0',
              `date_modified`    datetime NOT NULL,
              PRIMARY KEY (`product_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Per-variant EAN cache: one barcode per product_option_value (size/colour), resolved from Odoo
        // through odoo_product_variant_map and refreshed by cli/odoo_variant_barcode_sync.php. Drives the
        // EAN-first scan routing on the order panel (a single ocus_product.ean cannot hold a barcode per size).
        $this->db->query("
            CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "odoo_variant_barcode` (
              `product_option_value_id` int NOT NULL,
              `product_id`              int NOT NULL DEFAULT '0',
              `odoo_product_id`         int NOT NULL DEFAULT '0',
              `ean`                     varchar(20) NOT NULL DEFAULT '',
              `date_modified`           datetime NOT NULL,
              PRIMARY KEY (`product_option_value_id`),
              KEY `product_id` (`product_id`),
              KEY `ean` (`ean`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Customer-return items, grouped into "legs" so an order can have several partial returns over time
        // (leg 1, 2, …). Returns are built from the REGISTERED SALE RECEIPT (authoritative per-position price +
        // itemCode), so each row references a sale position: `pos_ref` = 'km:<sha1(itemCode)>' for a marked unit
        // (a КМ may be returned only once per order) or 'pos:<saleIndex>' for a non-marked line (aggregated,
        // `quantity` capped at the sold quantity). `item_code` holds the КМ actually sent (defaults to the sold
        // code — no re-scan — but may be an operator override). Kept separate from order_marking_code (the sale).
        $this->db->query("
            CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "order_return_code` (
              `return_code_id`    int NOT NULL AUTO_INCREMENT,
              `order_id`          int NOT NULL,
              `return_leg`        int NOT NULL DEFAULT '1',
              `sale_document_id`  varchar(80) NOT NULL DEFAULT '',
              `pos_ref`           varchar(80) NOT NULL,
              `item_code`         text,
              `text`              varchar(255) NOT NULL DEFAULT '',
              `price`             decimal(15,2) NOT NULL DEFAULT '0.00',
              `quantity`          decimal(15,3) NOT NULL DEFAULT '1.000',
              `document_id`       varchar(80) NOT NULL DEFAULT '',
              `fp`                varchar(32) NOT NULL DEFAULT '',
              `fiscalized`        tinyint(1) NOT NULL DEFAULT '0',
              `date_added`        datetime NOT NULL,
              `date_modified`     datetime NOT NULL,
              PRIMARY KEY (`return_code_id`),
              KEY `order_id` (`order_id`),
              UNIQUE KEY `leg_pos` (`order_id`,`return_leg`,`pos_ref`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // One row per receipt we submit, for EVERY order — including orders with no marked goods, which have no
        // order_marking_code rows at all. Without this there is no local record that such an order was fiscalized,
        // so the cron could not tell "not fiscalized yet" from "fiscalized, nothing to store" and would re-send
        // it on every run. Also the only place the sale receipt's ФП is kept (returns already keep theirs).
        $this->db->query("
            CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "order_fiscal_receipt` (
              `fiscal_receipt_id` int NOT NULL AUTO_INCREMENT,
              `order_id`          int NOT NULL,
              `document_id`       varchar(80) NOT NULL COMMENT 'OrangeData receipt id (oc-<order>-ship[-n] | …-return-<leg>)',
              `kind`              varchar(8) NOT NULL DEFAULT 'sale' COMMENT 'sale | return',
              `return_leg`        int NOT NULL DEFAULT '0' COMMENT '0 for a sale, else the return leg',
              `fiscalized`        tinyint(1) NOT NULL DEFAULT '0' COMMENT '1 only once the ФН returned an ФП',
              `fp`                varchar(32) NOT NULL DEFAULT '' COMMENT 'фискальный признак',
              `document_number`   varchar(32) NOT NULL DEFAULT '',
              `amount`            decimal(15,2) NOT NULL DEFAULT '0.00',
              `payment_type`      int DEFAULT NULL COMMENT 'checkClose payment type: 14 зачёт аванса / 2 безнал / 1 нал',
              `last_error`        varchar(1024) NOT NULL DEFAULT '',
              `date_added`        datetime NOT NULL,
              `date_modified`     datetime NOT NULL,
              PRIMARY KEY (`fiscal_receipt_id`),
              KEY `order_id` (`order_id`),
              UNIQUE KEY `document` (`document_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        require_once __DIR__ . '/FiscalBridge.php';
        (new FiscalBridge($this->db))->install();

        // Migration for installs created before check_backend existed (records which backend produced the verdict).
        $col = $this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "order_marking_code` LIKE 'check_backend'");
        if (!$col->num_rows) {
            $this->db->query("ALTER TABLE `" . DB_PREFIX . "order_marking_code` ADD `check_backend` varchar(16) NOT NULL DEFAULT '' AFTER `is_checked_offline`");
        }
    }

    /* ---- per-variant barcodes (EAN-first scan routing) ---- */

    /**
     * getVariantEans
     *
     * Returns [product_option_value_id => ean] for the given option-value ids, from the odoo_variant_barcode
     * cache. Blank/zero ids are ignored. Scope: order panel (order()) resolves each order line's own size
     * barcode so an EAN scan routes to the exact line; empties mean "not yet synced from Odoo".
     *
     * @param array $pov_ids product_option_value_id list
     * @return array [int product_option_value_id => string ean]
     */
    public function getVariantEans(array $pov_ids) {
        $ids = array();
        foreach ($pov_ids as $id) { if ((int) $id > 0) $ids[(int) $id] = (int) $id; }
        if (!$ids) return array();
        // Degrade gracefully to "no EAN" if the cache table was not created yet (fresh deploy before the module
        // settings are saved or the backfill CLI is run), instead of 500-ing the whole order panel.
        try {
            $q = $this->db->query("SELECT product_option_value_id, ean FROM `" . DB_PREFIX . "odoo_variant_barcode` WHERE ean <> '' AND product_option_value_id IN (" . implode(',', $ids) . ")");
        } catch (Exception $e) {
            return array();
        }
        $out = array();
        foreach ($q->rows as $r) { $out[(int) $r['product_option_value_id']] = $r['ean']; }
        return $out;
    }

    /**
     * getProductEans
     *
     * Returns [product_id => ean] from ocus_product for the given products (non-empty only). Scope: order
     * panel fallback for single-variant goods, which have no option row and so no per-variant barcode.
     *
     * @param array $product_ids
     * @return array [int product_id => string ean]
     */
    public function getProductEans(array $product_ids) {
        $ids = array();
        foreach ($product_ids as $id) { if ((int) $id > 0) $ids[(int) $id] = (int) $id; }
        if (!$ids) return array();
        $q = $this->db->query("SELECT product_id, ean FROM `" . DB_PREFIX . "product` WHERE ean <> '' AND product_id IN (" . implode(',', $ids) . ")");
        $out = array();
        foreach ($q->rows as $r) { $out[(int) $r['product_id']] = $r['ean']; }
        return $out;
    }

    /**
     * saveVariantBarcode
     *
     * Upserts one product_option_value's barcode. Scope: cli/odoo_variant_barcode_sync.php backfill — the
     * only writer of odoo_variant_barcode; the order panel only reads it.
     *
     * @param int    $pov_id          product_option_value_id (primary key)
     * @param int    $product_id
     * @param int    $odoo_product_id source Odoo variant id (for traceability)
     * @param string $ean
     */
    public function saveVariantBarcode($pov_id, $product_id, $odoo_product_id, $ean) {
        $this->db->query("
            INSERT INTO `" . DB_PREFIX . "odoo_variant_barcode` SET
                product_option_value_id = '" . (int) $pov_id . "', product_id = '" . (int) $product_id . "',
                odoo_product_id = '" . (int) $odoo_product_id . "', ean = '" . $this->db->escape($ean) . "', date_modified = NOW()
            ON DUPLICATE KEY UPDATE
                product_id = '" . (int) $product_id . "', odoo_product_id = '" . (int) $odoo_product_id . "',
                ean = '" . $this->db->escape($ean) . "', date_modified = NOW()
        ");
    }

    /**
     * getVariantMapRows
     *
     * Returns the Odoo↔OpenCart variant mapping rows that carry a product_option_value_id, so the backfill can
     * ask Odoo for each variant's barcode and store it per option value. Scope: cli backfill only.
     *
     * @return array rows of [odoo_product_id, opencart_product_id, product_option_value_id]
     */
    public function getVariantMapRows() {
        return $this->db->query("
            SELECT odoo_product_id, opencart_product_id, opencart_product_option_id AS product_option_value_id
            FROM `" . DB_PREFIX . "odoo_product_variant_map`
            WHERE opencart_product_option_id > 0
        ")->rows;
    }

    /* ---- product marking ---- */

    /**
     * parseCategoryMap
     *
     * Normalises the marked-categories setting into [category_id => group_id]. Accepts the structured form
     * (array of ['category_id','group_id'] rows, as saved by the picker UI) or the legacy
     * "category_id:group_id" per-line string. Scope: callers pass the result to getProductMarking().
     *
     * @param array|string $value
     * @return array
     */
    public static function parseCategoryMap($value) {
        $map = array();
        if (is_array($value)) {
            foreach ($value as $row) {
                if (isset($row['category_id']) && isset($row['group_id']) && (int) $row['category_id']) {
                    $map[(int) $row['category_id']] = (int) $row['group_id'];
                }
            }
            return $map;
        }
        foreach (preg_split('/\r\n|\r|\n/', (string) $value) as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, ':') === false) continue;
            list($c, $g) = explode(':', $line, 2);
            $map[(int) trim($c)] = (int) trim($g);
        }
        return $map;
    }

    /** Returns the explicit per-product override row, or null when the product uses category defaults. */
    public function getMarkingOverride($product_id) {
        $q = $this->db->query("SELECT is_marked, marking_group_id FROM `" . DB_PREFIX . "product_marking` WHERE product_id = '" . (int)$product_id . "'");
        return $q->num_rows ? array('is_marked' => (int)$q->row['is_marked'], 'marking_group_id' => (int)$q->row['marking_group_id']) : null;
    }

    /**
     * getProductMarking
     *
     * Resolves whether a product is a marked good and its товарная группа. Precedence:
     *   1. explicit per-product override (product_marking row) — force yes/no;
     *   2. otherwise, category membership: marked if any of the product's categories (or their ancestors)
     *      appears in $categoryGroupMap, taking that group.
     *
     * @param int   $product_id
     * @param array $categoryGroupMap [category_id => group_id] from parseCategoryMap().
     * @return array ['is_marked' => int, 'marking_group_id' => int]
     */
    public function getProductMarking($product_id, array $categoryGroupMap = array()) {
        $override = $this->getMarkingOverride($product_id);
        if ($override !== null) {
            return $override; // authoritative (force mark or force unmark)
        }
        if ($categoryGroupMap) {
            $q = $this->db->query("
                SELECT DISTINCT cp.path_id
                FROM `" . DB_PREFIX . "product_to_category` p2c
                JOIN `" . DB_PREFIX . "category_path` cp ON cp.category_id = p2c.category_id
                WHERE p2c.product_id = '" . (int)$product_id . "'
            ");
            foreach ($q->rows as $r) {
                $cid = (int) $r['path_id'];
                if (isset($categoryGroupMap[$cid])) {
                    return array('is_marked' => 1, 'marking_group_id' => (int) $categoryGroupMap[$cid]);
                }
            }
        }
        return array('is_marked' => 0, 'marking_group_id' => 0);
    }

    public function setProductMarking($product_id, $is_marked, $marking_group_id) {
        $this->db->query("
            INSERT INTO `" . DB_PREFIX . "product_marking` SET
                product_id = '" . (int)$product_id . "', is_marked = '" . (int)$is_marked . "',
                marking_group_id = '" . (int)$marking_group_id . "', date_modified = NOW()
            ON DUPLICATE KEY UPDATE
                is_marked = '" . (int)$is_marked . "', marking_group_id = '" . (int)$marking_group_id . "', date_modified = NOW()
        ");
    }

    /** Removes a per-product override so the product falls back to category-based marking. */
    public function deleteProductMarking($product_id) {
        $this->db->query("DELETE FROM `" . DB_PREFIX . "product_marking` WHERE product_id = '" . (int)$product_id . "'");
    }

    /* ---- marking codes ---- */

    public function getOrderMarkingCodes($order_id) {
        return $this->db->query("SELECT * FROM `" . DB_PREFIX . "order_marking_code` WHERE order_id = '" . (int)$order_id . "' ORDER BY order_product_id, unit_index")->rows;
    }

    public function saveScannedCode(array $d) {
        $this->db->query("
            INSERT INTO `" . DB_PREFIX . "order_marking_code` SET
                order_id = '" . (int)$d['order_id'] . "', order_product_id = '" . (int)$d['order_product_id'] . "',
                product_id = '" . (int)$d['product_id'] . "', unit_index = '" . (int)$d['unit_index'] . "',
                km_raw = '" . $this->db->escape($d['km_raw']) . "', km_base64 = '" . $this->db->escape($d['km_base64']) . "',
                date_added = NOW(), date_modified = NOW()
            ON DUPLICATE KEY UPDATE
                marking_code_id = LAST_INSERT_ID(marking_code_id),
                km_raw = '" . $this->db->escape($d['km_raw']) . "', km_base64 = '" . $this->db->escape($d['km_base64']) . "',
                is_sale_allowed = NULL, status_code = NULL, reason_code = NULL, reason_text = '',
                req_id = '', req_timestamp = NULL, tag1265 = '', response_json = NULL, date_modified = NOW()
        ");
        return (int)$this->db->getLastId();
    }

    public function saveCheckResult($id, array $r) {
        $this->db->query("
            UPDATE `" . DB_PREFIX . "order_marking_code` SET
                is_sale_allowed = " . (isset($r['is_sale_allowed']) && $r['is_sale_allowed'] !== null ? "'" . (int)$r['is_sale_allowed'] . "'" : "NULL") . ",
                status_code = " . (isset($r['status_code']) && $r['status_code'] !== null ? "'" . (int)$r['status_code'] . "'" : "NULL") . ",
                reason_code = " . (isset($r['reason_code']) && $r['reason_code'] !== null ? "'" . (int)$r['reason_code'] . "'" : "NULL") . ",
                reason_text = '" . $this->db->escape(isset($r['reason_text']) ? $r['reason_text'] : '') . "',
                req_id = '" . $this->db->escape(isset($r['req_id']) ? $r['req_id'] : '') . "',
                req_timestamp = " . (isset($r['req_timestamp']) && $r['req_timestamp'] !== null ? "'" . (int)$r['req_timestamp'] . "'" : "NULL") . ",
                tag1265 = '" . $this->db->escape(isset($r['tag1265']) ? $r['tag1265'] : '') . "',
                is_checked_offline = '" . (int)(!empty($r['is_checked_offline'])) . "',
                check_backend = '" . $this->db->escape(isset($r['check_backend']) ? $r['check_backend'] : '') . "',
                gtin ='" . $this->db->escape(isset($r['gtin']) ? $r['gtin'] : '') . "',
                " . (isset($r['pg']) && $r['pg'] !== null ? "pg = '" . (int)$r['pg'] . "'," : "") . "
                response_json = '" . $this->db->escape(isset($r['response_json']) ? $r['response_json'] : '') . "',
                checked_at = NOW(), date_modified = NOW()
            WHERE marking_code_id = '" . (int)$id . "'
        ");
    }

    /** Records the document id on all order codes (pending, before ФН confirmation). */
    public function setDocumentId($order_id, $document_id) {
        $this->db->query("UPDATE `" . DB_PREFIX . "order_marking_code` SET document_id = '" . $this->db->escape($document_id) . "', date_modified = NOW() WHERE order_id = '" . (int)$order_id . "'");
    }

    /** Marks codes fiscalized (only after the ФН confirms, i.e. fp present). */
    public function markFiscalized($order_id, $document_id) {
        $this->db->query("UPDATE `" . DB_PREFIX . "order_marking_code` SET fiscalized = '1', document_id = '" . $this->db->escape($document_id) . "', date_modified = NOW() WHERE order_id = '" . (int)$order_id . "'");
    }

    public function deleteCode($id) {
        $this->db->query("DELETE FROM `" . DB_PREFIX . "order_marking_code` WHERE marking_code_id = '" . (int)$id . "' AND fiscalized = '0'");
    }

    /* ---- return codes (возврат прихода) ---- */

    /**
     * getReturnCodes
     *
     * All stored return-unit rows for an order, across every leg (ordered by leg then line/unit). Used by the
     * return panel to show issued/pending returns and by fiscalizeReturn() to tell which units are already
     * returned (a sold unit may be returned only once). Degrades to [] if the table is not created yet.
     * Scope: OrangeDataService::fiscalizeReturn and the admin return panel.
     *
     * @param int $order_id
     * @return array rows
     */
    public function getReturnCodes($order_id) {
        // Swallow ONLY "table does not exist" (MySQL errno 1146 — fresh deploy before install()); any other
        // schema/SQL error must surface, so it is never mistaken for "nothing returned" (which would let a unit
        // be refunded twice). OpenCart's mysqli wrapper throws with "Error No: <errno>" in the message.
        try {
            return $this->db->query("SELECT * FROM `" . DB_PREFIX . "order_return_code` WHERE order_id = '" . (int)$order_id . "' ORDER BY return_leg, pos_ref")->rows;
        } catch (Exception $e) {
            if (strpos($e->getMessage(), 'Error No: 1146') !== false) {
                return array();
            }
            throw $e;
        }
    }

    /**
     * getNextReturnLeg
     *
     * The next return-leg number for an order = max(existing leg)+1 (1 when none). Each distinct partial return
     * is its own leg, giving a stable idempotent receipt id oc-<order>-return-<leg>. Scope: fiscalizeReturn().
     *
     * @param int $order_id
     * @return int
     */
    public function getNextReturnLeg($order_id) {
        $q = $this->db->query("SELECT MAX(return_leg) m FROM `" . DB_PREFIX . "order_return_code` WHERE order_id = '" . (int)$order_id . "'");
        return $q->num_rows && $q->row['m'] !== null ? (int)$q->row['m'] + 1 : 1;
    }

    /**
     * saveReturnItem
     *
     * Upserts one returned sale-receipt position into a leg (idempotent on retry via UNIQUE(order_id,return_leg,
     * pos_ref)). pos_ref = 'km:<sha1(itemCode)>' (marked, quantity 1) or 'pos:<saleIndex>' (non-marked aggregate).
     * Scope: fiscalizeReturn() while building a leg.
     *
     * @param array $d order_id, return_leg, sale_document_id, pos_ref, item_code, text, price, quantity
     */
    public function saveReturnItem(array $d) {
        $set = "
                order_id = '" . (int)$d['order_id'] . "', return_leg = '" . (int)$d['return_leg'] . "',
                sale_document_id = '" . $this->db->escape(isset($d['sale_document_id']) ? $d['sale_document_id'] : '') . "',
                pos_ref = '" . $this->db->escape($d['pos_ref']) . "',
                item_code = '" . $this->db->escape(isset($d['item_code']) ? $d['item_code'] : '') . "',
                text = '" . $this->db->escape(isset($d['text']) ? substr($d['text'], 0, 255) : '') . "',
                price = '" . number_format((float)(isset($d['price']) ? $d['price'] : 0), 2, '.', '') . "',
                quantity = '" . number_format((float)(isset($d['quantity']) ? $d['quantity'] : 1), 3, '.', '') . "'";
        $this->db->query("INSERT INTO `" . DB_PREFIX . "order_return_code` SET " . $set . ", date_added = NOW(), date_modified = NOW()
            ON DUPLICATE KEY UPDATE item_code = VALUES(item_code), sale_document_id = VALUES(sale_document_id),
                text = VALUES(text), price = VALUES(price), quantity = VALUES(quantity), date_modified = NOW()");
    }

    /** Records the return document id on a leg's rows (pending, before ФН confirmation). Scope: fiscalizeReturn(). */
    public function setReturnDocumentId($order_id, $return_leg, $document_id) {
        $this->db->query("UPDATE `" . DB_PREFIX . "order_return_code` SET document_id = '" . $this->db->escape($document_id) . "', date_modified = NOW() WHERE order_id = '" . (int)$order_id . "' AND return_leg = '" . (int)$return_leg . "'");
    }

    /** Marks a return leg fiscalized (only after the ФН confirms, i.e. fp present). Scope: fiscalizeReturn(). */
    public function markReturnFiscalized($order_id, $return_leg, $document_id, $fp) {
        $this->db->query("UPDATE `" . DB_PREFIX . "order_return_code` SET fiscalized = '1', document_id = '" . $this->db->escape($document_id) . "', fp = '" . $this->db->escape((string)$fp) . "', date_modified = NOW() WHERE order_id = '" . (int)$order_id . "' AND return_leg = '" . (int)$return_leg . "'");
    }

    /**
     * deleteReturnLeg
     *
     * Removes a leg's NOT-yet-fiscalized rows. Scope: fiscalizeReturn() cleans up a leg it just persisted when
     * createDocument fails outright (not 201/409), so a hard error does not leave abandoned rows / burn leg
     * numbers. Never touches a fiscalized leg.
     */
    public function deleteReturnLeg($order_id, $return_leg) {
        $this->db->query("DELETE FROM `" . DB_PREFIX . "order_return_code` WHERE order_id = '" . (int)$order_id . "' AND return_leg = '" . (int)$return_leg . "' AND fiscalized = '0'");
    }

    /* ------------------------------------------------------------------ *
     *  Fiscal receipts (order_fiscal_receipt) — one row per submitted receipt, for every order
     * ------------------------------------------------------------------ */

    /**
     * recordReceipt
     *
     * Upserts the receipt row by document_id (the id is unique per receipt, and a retry of the same id must
     * update, not duplicate). Call it when a document is accepted (fiscalized 0, "pending") and again when the
     * ФН confirms it (fiscalized 1 + fp). Scope: OrangeDataService fiscalize/confirm paths.
     *
     * @param array $d order_id, document_id, kind, return_leg, fiscalized, fp, document_number, amount,
     *                 payment_type, last_error — all optional except order_id + document_id.
     */
    public function recordReceipt(array $d) {
        $previous = $this->db->query("SELECT * FROM `" . DB_PREFIX . "order_fiscal_receipt` WHERE document_id='" . $this->db->escape($d['document_id']) . "'");
        if ($previous->num_rows) {
            if ((int)$previous->row['order_id'] !== (int)$d['order_id']) throw new RuntimeException('Receipt belongs to another order');
            if (!empty($previous->row['fiscalized'])) {
                if (!empty($d['fp']) && (string)$d['fp'] !== $previous->row['fp']) throw new RuntimeException('Fiscal sign cannot be replaced');
                return;
            }
        }
        $set = array(
            "order_id = '" . (int) $d['order_id'] . "'",
            "document_id = '" . $this->db->escape($d['document_id']) . "'",
            "kind = '" . $this->db->escape(isset($d['kind']) ? $d['kind'] : 'sale') . "'",
            "return_leg = '" . (int) (isset($d['return_leg']) ? $d['return_leg'] : 0) . "'",
            "fiscalized = '" . (int) (!empty($d['fiscalized'])) . "'",
            "fp = '" . $this->db->escape(isset($d['fp']) ? (string) $d['fp'] : '') . "'",
            "document_number = '" . $this->db->escape(isset($d['document_number']) ? (string) $d['document_number'] : '') . "'",
            "amount = '" . (float) (isset($d['amount']) ? $d['amount'] : 0) . "'",
            "payment_type = " . (isset($d['payment_type']) && $d['payment_type'] !== null ? "'" . (int) $d['payment_type'] . "'" : 'NULL'),
            "last_error = '" . $this->db->escape(isset($d['last_error']) ? (string) $d['last_error'] : '') . "'",
            "date_modified = NOW()",
        );
        // On a retry keep the first date_added, and never downgrade a confirmed receipt back to pending.
        $update = array_slice($set, 2);
        $update[] = "fiscalized = GREATEST(fiscalized, '" . (int) (!empty($d['fiscalized'])) . "')";

        $this->db->query("INSERT INTO `" . DB_PREFIX . "order_fiscal_receipt` SET " . implode(', ', $set) . ", date_added = NOW()
            ON DUPLICATE KEY UPDATE " . implode(', ', $update));
    }

    /** All receipts of an order, newest first. Scope: admin panel / diagnostics. */
    public function getOrderReceipts($order_id) {
        return $this->db->query("SELECT * FROM `" . DB_PREFIX . "order_fiscal_receipt` WHERE order_id = '" . (int)$order_id . "' ORDER BY fiscal_receipt_id DESC")->rows;
    }

    /** A purchased gift certificate with no physical/order-product lines is handled by the payment gateway. */
    public function isVoucherOnlyOrder($order_id) {
        $order_id = (int) $order_id;
        $result = $this->db->query("SELECT
            EXISTS(SELECT 1 FROM `" . DB_PREFIX . "order_voucher` WHERE order_id = '" . $order_id . "') AS has_voucher,
            EXISTS(SELECT 1 FROM `" . DB_PREFIX . "order_product` WHERE order_id = '" . $order_id . "') AS has_product");
        return !empty($result->row['has_voucher']) && empty($result->row['has_product']);
    }

    /**
     * Returns one normalized SALE-fiscalization state per order. The receipt table is authoritative; fully
     * fiscalized marking rows are only a compatibility fallback for receipts issued before that table existed.
     * A scan by itself is never fiscalization evidence. Scope: admin order list + order info.
     *
     * @param array  $order_ids
     * @param string $since         First date on which a missing AlfaBank receipt can be considered overdue.
     * @param array  $due_statuses  Current order statuses that mean shipment-or-later.
     * @return array [order_id => normalized state]
     */
    public function getOrderFiscalizationStatuses(array $order_ids, $since = '', array $due_statuses = array()) {
        $ids = array();
        foreach ($order_ids as $id) { if ((int)$id > 0) $ids[(int)$id] = (int)$id; }
        if (!$ids) return array();

        $idSql = implode(',', $ids);
        $orders = $this->db->query("SELECT o.order_id, o.total, o.payment_code, o.order_status_id, o.date_added,
                (EXISTS(SELECT 1 FROM `" . DB_PREFIX . "order_voucher` ov WHERE ov.order_id = o.order_id)
                 AND NOT EXISTS(SELECT 1 FROM `" . DB_PREFIX . "order_product` op WHERE op.order_id = o.order_id)) AS voucher_only,
                EXISTS(SELECT 1 FROM `" . DB_PREFIX . "alfabank_order` ao
                       WHERE ao.order_id = o.order_id
                         AND (ao.status_deposited IN (1,2,4)
                              OR ao.order_amount_deposited > 0
                              OR ao.order_amount_refunded > 0)) AS alfabank_paid
            FROM `" . DB_PREFIX . "order` o WHERE o.order_id IN (" . $idSql . ")")->rows;

        // Confirmed wins over pending/failed; within the same state the latest attempt wins.
        $receiptByOrder = array();
        $receipts = $this->db->query("SELECT * FROM `" . DB_PREFIX . "order_fiscal_receipt`
            WHERE kind = 'sale' AND order_id IN (" . $idSql . ")
            ORDER BY order_id, fiscalized DESC, fiscal_receipt_id DESC")->rows;
        foreach ($receipts as $receipt) {
            $oid = (int)$receipt['order_id'];
            if (!isset($receiptByOrder[$oid])) $receiptByOrder[$oid] = $receipt;
        }

        $markingByOrder = array();
        $markings = $this->db->query("SELECT order_id, COUNT(*) AS marking_rows,
                SUM(fiscalized = 1) AS fiscalized_rows,
                SUM(document_id = '') AS rows_without_document,
                COUNT(DISTINCT CASE WHEN fiscalized = 1 THEN document_id END) AS document_count,
                MAX(CASE WHEN fiscalized = 1 THEN document_id ELSE '' END) AS document_id,
                MAX(date_modified) AS date_modified
            FROM `" . DB_PREFIX . "order_marking_code`
            WHERE order_id IN (" . $idSql . ") GROUP BY order_id")->rows;
        foreach ($markings as $marking) $markingByOrder[(int)$marking['order_id']] = $marking;

        require_once __DIR__ . '/FiscalBridge.php';
        $bridge = new FiscalBridge($this->db);
        $owners = array();
        if ($bridge->enabled()) {
            foreach ($this->db->query("SELECT b.order_id,b.issuer,COALESCE(SUM(r.amount),0) AS confirmed_amount FROM `" . DB_PREFIX . "fiscal_bridge_order` b LEFT JOIN `" . DB_PREFIX . "order_fiscal_receipt` r ON r.order_id=b.order_id AND r.kind='sale' AND r.fiscalized=1 WHERE b.order_id IN (" . $idSql . ") GROUP BY b.order_id,b.issuer")->rows as $owner) $owners[(int)$owner['order_id']]=$owner;
        }
        $out = array();
        foreach ($orders as $order) {
            $oid = (int)$order['order_id'];
            $out[$oid] = self::resolveFiscalizationState(
                $order,
                isset($receiptByOrder[$oid]) ? $receiptByOrder[$oid] : null,
                isset($markingByOrder[$oid]) ? $markingByOrder[$oid] : null,
                $since,
                $due_statuses
            );
            if (isset($owners[$oid]) && $owners[$oid]['issuer']==='odoo') {
                $out[$oid] = self::applyBridgeState($out[$oid], $order['total'], $owners[$oid]['confirmed_amount']);
            }
        }
        return $out;
    }

    public static function applyBridgeState(array $state, $total, $confirmed) {
        $state['source']='odoo';
        if ((int)round($confirmed*100)!==(int)round($total*100)) {
            $state['code']='pending';
            $state['last_error']='Чек оформляется в Odoo; подтверждено ' . number_format($confirmed,2,'.','') . ' из ' . number_format($total,2,'.','');
        }
        return $state;
    }

    /** Pure precedence/classification helper, kept public so the bookkeeping rules can be unit-tested. */
    public static function resolveFiscalizationState(array $order, $receipt = null, $marking = null, $since = '', array $due_statuses = array()) {
        $state = array(
            'code' => 'not_applicable', 'source' => '', 'document_id' => '', 'fp' => '',
            'document_number' => '', 'amount' => '', 'last_error' => '', 'date_modified' => '',
            'alfabank_paid' => !empty($order['alfabank_paid']),
        );

        if (is_array($receipt)) {
            $state['source']          = 'receipt';
            $state['document_id']     = isset($receipt['document_id']) ? (string)$receipt['document_id'] : '';
            $state['fp']              = isset($receipt['fp']) ? (string)$receipt['fp'] : '';
            $state['document_number'] = isset($receipt['document_number']) ? (string)$receipt['document_number'] : '';
            $state['amount']          = isset($receipt['amount']) ? (string)$receipt['amount'] : '';
            $state['last_error']      = isset($receipt['last_error']) ? (string)$receipt['last_error'] : '';
            $state['date_modified']   = isset($receipt['date_modified']) ? (string)$receipt['date_modified'] : '';
            if (!empty($receipt['fiscalized'])) {
                $state['code'] = 'fiscalized';
            } elseif ($state['last_error'] !== '') {
                $state['code'] = 'failed';
            } else {
                $state['code'] = 'pending';
            }
            return $state;
        }

        // Legacy evidence is valid only when every stored code was fiscalized and every row has a document id.
        // This deliberately excludes ordinary CDEK scans, whose fiscalized flags remain zero.
        if (is_array($marking) && (int)$marking['marking_rows'] > 0
            && (int)$marking['fiscalized_rows'] === (int)$marking['marking_rows']
            && (int)$marking['rows_without_document'] === 0
            && (int)$marking['document_count'] === 1
            && !empty($marking['document_id'])) {
            $state['code']          = 'legacy_fiscalized';
            $state['source']        = 'marking';
            $state['document_id']   = (string)$marking['document_id'];
            $state['date_modified'] = isset($marking['date_modified']) ? (string)$marking['date_modified'] : '';
            return $state;
        }

        if (!empty($order['voucher_only'])) {
            $state['code'] = 'voucher_not_required';
            return $state;
        }

        // Alfabank needs its own "paid" flag because the order row reaches a due status (e.g. via admin or
        // the delivery flow) independently of the deposit being confirmed. Yandex payment methods don't have
        // that gap: the order sits at Pending until the Yandex/YCP payment webhook itself calls
        // addOrderHistory() to advance it, so reaching a due status already IS the paid signal — no separate
        // flag to join on.
        $payment_code = (string)$order['payment_code'];
        $isPaidAlfabank = $payment_code === 'alfabank' && !empty($order['alfabank_paid']);
        $isPaidViaYandex = in_array($payment_code, array('yandexplusplus', 'yandexplusplus_card', 'ycp'), true);

        if ($isPaidAlfabank || $isPaidViaYandex) {
            $isDue = $since !== '' && substr((string)$order['date_added'], 0, 10) >= $since
                && in_array((int)$order['order_status_id'], array_map('intval', $due_statuses), true);
            $state['code'] = $isDue ? 'missing' : 'not_recorded';
        }
        return $state;
    }

    /**
     * findUnfiscalizedOrders
     *
     * Orders that should have a sale receipt but have none confirmed. "Already fiscalized" is true if either a
     * confirmed receipt row exists OR (legacy, before order_fiscal_receipt existed) a marking row is fiscalized.
     * Bounded by a start date so the years of historic orders that predate this module are never touched.
     *
     * Scope: OrangeDataService::cronFiscalizeOrders().
     *
     * @param string $since        'YYYY-MM-DD' — only orders added on/after this date.
     * @param array  $paymentCodes allowed order.payment_code values.
     * @param array  $statusIds    allowed order.order_status_id values (empty = any non-zero status).
     * @param int    $limit        batch size.
     * @return array order rows
     */
    public function findUnfiscalizedOrders($since, array $paymentCodes, array $statusIds, $limit = 50) {
        if (!$paymentCodes) {
            return array();
        }
        $codes = array();
        foreach ($paymentCodes as $c) { $codes[] = "'" . $this->db->escape($c) . "'"; }

        $statusSql = '';
        if ($statusIds) {
            $ids = array();
            foreach ($statusIds as $s) { $ids[] = (int) $s; }
            $statusSql = " AND o.order_status_id IN (" . implode(',', $ids) . ")";
        } else {
            $statusSql = " AND o.order_status_id > 0";
        }

        return $this->db->query("
            SELECT o.order_id, o.payment_code, o.order_status_id, o.total, o.currency_value, o.date_added,
                   CONCAT(o.firstname, ' ', o.lastname) AS customer_name
            FROM `" . DB_PREFIX . "order` o
            WHERE o.payment_code IN (" . implode(',', $codes) . ")
              AND o.date_added >= '" . $this->db->escape($since) . "'
              " . $statusSql . "
              AND NOT EXISTS (SELECT 1 FROM `" . DB_PREFIX . "order_fiscal_receipt` r
                              WHERE r.order_id = o.order_id AND r.kind = 'sale' AND r.fiscalized = '1')
              AND NOT EXISTS (SELECT 1 FROM `" . DB_PREFIX . "order_marking_code` m
                              WHERE m.order_id = o.order_id AND m.fiscalized = '1')
              AND NOT (EXISTS (SELECT 1 FROM `" . DB_PREFIX . "order_voucher` ov WHERE ov.order_id = o.order_id)
                       AND NOT EXISTS (SELECT 1 FROM `" . DB_PREFIX . "order_product` op WHERE op.order_id = o.order_id))
            ORDER BY o.order_id ASC
            LIMIT " . (int) $limit)->rows;
    }
}
