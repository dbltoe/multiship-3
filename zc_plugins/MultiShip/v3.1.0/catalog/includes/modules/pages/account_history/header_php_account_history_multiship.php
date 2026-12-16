<?php
// ---------------------------------------------------------------------------
// Part of the Multiple Shipping Addresses plugin for Zen Cart
//
// Copyright (C) 2014-2017, Vinos de Frutas Tropicales (lat9)
//
// @license  https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0
// ---------------------------------------------------------------------------
//
if (count($accountHistory) > 0) {
    foreach ($accountHistory as &$currentOrder) {
        // -----
        // v3.1.0: the total is left as core formatted it. This used to replace it with the
        // order's raw figure, so the list showed 137.3193 where every other order showed a price.
        //
        $check = $db->Execute(
            "SELECT orders_id FROM " . TABLE_ORDERS_MULTISHIP . "
              WHERE orders_id = " . (int)$currentOrder['orders_id'] . "
              LIMIT 1"
        );
        if (!$check->EOF) {
            $currentOrder['order_name'] = MULTISHIP_MULTIPLE_ADDRESSES;
        }
    }
}