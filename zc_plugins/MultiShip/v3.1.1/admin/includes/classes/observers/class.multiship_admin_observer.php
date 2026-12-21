<?php
// ---------------------------------------------------------------------------
// Part of the Multiple Shipping Addresses plugin for Zen Cart
//
// Copyright (C) 2014-2017, Vinos de Frutas Tropicales (lat9)
//
// @license  https://www.gnu.org/licenses/old-licenses/gpl-2.0.html GNU General Public License v2.0
// ---------------------------------------------------------------------------

if (!defined('IS_ADMIN_FLAG') || IS_ADMIN_FLAG !== true) {
  die('Illegal Access');
}

class multiship_observer extends base
{
    protected $eventID = '';

    public function __construct ()
    {
        $this->attach(
            $this, 
            array(
                // -----
                // Issued by /includes/classes/order.php.
                //
                // ORDER_QUERY_ADMIN_COMPLETE used to be attached alongside this, because the
                // pre-1.5.6 admin order class emitted only that one. Every version this plugin
                // now supports emits both, in a fixed order -- NOTIFY_ORDER_AFTER_QUERY first,
                // then ORDER_QUERY_ADMIN_COMPLETE marked @deprecated since v1.5.6 -- verified
                // on the 2.0 branch (order.php:381/387) and on 2.3 (365/372). The deprecated
                // one could therefore never be the notification that did the work.
                //
                'NOTIFY_ORDER_AFTER_QUERY',

                //-Issued by /admin/orders.php
                'NOTIFY_ADMIN_ORDERS_MENU_LEGEND',
                'NOTIFY_ADMIN_ORDERS_SHOW_ORDER_DIFFERENCE',
                'NOTIFY_ADMIN_ORDERS_UPDATE_ORDER_START',       //-Added by multiship!
                'NOTIFY_ADMIN_ORDERS_EDIT_BEGIN',
                'NOTIFY_ADMIN_ORDERS_EXTRA_STATUS_INPUTS',      //-Added by multiship!

                // -----
                // How the per-address product breakdown reaches the order-detail page in v3.0.0.
                //
                // lat9's version had a patched core orders.php include
                // includes/modules/multiship_orders_products.php directly. An encapsulated plugin
                // ships no core files, so that module had no way in and the admin showed who the
                // order was going to without ever showing what each person was to receive.
                //
                // Core emits this notifier immediately below the purchased-products table, with
                // by-reference content it then echoes -- exactly the position the patch occupied.
                //
                'NOTIFY_ADMIN_ORDERS_CONTENT_UNDER_PRODUCTS',


                //-Issued by /admin/includes/functions/general.php::zen_remove_order
                'NOTIFIER_ADMIN_ZEN_REMOVE_ORDER'
            )
        );
    }
  
    public function update(&$class, $eventID, $p1, &$p2, &$p3, &$p4, &$p5) 
    {
        global $db;
        $this->eventID = $eventID;

        switch ($eventID) {
            // -----
            // $p2 is the orders_id: notify('NOTIFY_ORDER_AFTER_QUERY', IS_ADMIN_FLAG, $this->orderId).
            //
            // This used to be the second half of a fall-through from ORDER_QUERY_ADMIN_COMPLETE,
            // with a processed_order flag stopping the two notifications doing the work twice.
            // Both are gone. See the attach list above for why the deprecated notification could
            // never win that race on any supported version; the flag only ever guarded it, and
            // this case was never guarded at all, so behavior here is unchanged.
            //
            case 'NOTIFY_ORDER_AFTER_QUERY':
                if (empty($p2)) {
                    $this->logError('Invalid notification parameters: ' . json_encode($p2));
                }
                $orders_id = (int)$p2;

                $multiship_orders = $db->Execute(
                    "SELECT orders_multiship_id, delivery_name as name, delivery_company as company, delivery_street_address as street_address, delivery_suburb as suburb, 
                            delivery_city as city, delivery_postcode as postcode, delivery_state as state, delivery_country as country, delivery_address_format_id as address_format_id, 
                            orders_status, content_type 
                       FROM " . TABLE_ORDERS_MULTISHIP . " 
                      WHERE orders_id = $orders_id"
                );
                // -----
                // Carried inside $order->info rather than as $order->multiship_info.
                //
                // The order class declares its properties (public array $info = []), and PHP 8.2
                // deprecates creating one that was never declared -- "Creation of dynamic property
                // order::$multiship_info is deprecated". A plugin cannot add a property to a core
                // class, but $info is already an array we are permitted to extend, and
                // is_multiship_order below has always lived there. Same storage, no deprecation,
                // and it removes a dependency on core never declaring that name itself.
                //
                $class->info['is_multiship_order'] = !$multiship_orders->EOF;
                $class->info['multiship_info'] = array();
                while (!$multiship_orders->EOF) {
                    $multiship_id = $multiship_orders->fields['orders_multiship_id'];
                    unset($multiship_orders->fields['orders_multiship_id']);
                    $class->info['multiship_info'][$multiship_id]['info'] = $multiship_orders->fields;

                    $multiship_totals = $db->Execute(
                        "SELECT title, text, value, class
                           FROM " . TABLE_ORDERS_MULTISHIP_TOTAL . "
                          WHERE orders_multiship_id = $multiship_id
                       ORDER BY sort_order"
                    );
                    $class->info['multiship_info'][$multiship_id]['totals'] = array();
                    while (!$multiship_totals->EOF) {
                        $class->info['multiship_info'][$multiship_id]['totals'][] = $multiship_totals->fields;
                        $multiship_totals->MoveNext();
                    }
                    unset ($multiship_totals);
          
                    $multiship_orders->MoveNext();
                }
                unset ($multiship_orders);
        
                $orders_products = $db->Execute(
                    "SELECT orders_multiship_id 
                       FROM " . TABLE_ORDERS_PRODUCTS . " 
                      WHERE orders_id = $orders_id 
                   ORDER BY orders_products_id"
                );
                if ($orders_products->RecordCount() != count($class->products)) {
                    $this->logError('orders_products count mismatch, current: ' . $orders_products->RecordCount() . ', in order: ' . count($class->products));
                }
                $i = 0;
                while (!$orders_products->EOF) {
                    $class->products[$i]['orders_multiship_id'] = $orders_products->fields['orders_multiship_id'];
                    $i++;
                    $orders_products->MoveNext();
                }
                unset($orders_products);
                break;
      
            case 'NOTIFIER_ADMIN_ZEN_REMOVE_ORDER':
                if (!isset($p2) || ((int)$p2) <= 0) {
                    $this->logError("Missing or invalid orders_id in notification params array ($p2).");
                }
                $orders_id = (int)$p2;
                $db->Execute("DELETE FROM " . TABLE_ORDERS_MULTISHIP . " WHERE orders_id = $orders_id");
                $db->Execute("DELETE FROM " . TABLE_ORDERS_MULTISHIP_TOTAL . " WHERE orders_id = $orders_id");
                break;

            case 'NOTIFY_ADMIN_ORDERS_MENU_LEGEND':
                // -----
                // v3.1.0: the marker is drawn in the page. It used to be an image looked
                // for in the admin's own images folder, where it never was.
                //
                $p2 .= ' ' . $this->multishipMarker() . ' ' . TEXT_MULTISHIP_ORDER;
                break;
                
            case 'NOTIFY_ADMIN_ORDERS_SHOW_ORDER_DIFFERENCE':
                if ($this->isMultiShipOrder($p2['orders_id'])) {
                    $p3 .= $this->multishipMarker() . '&nbsp;';
                }
                break;
                
            case 'NOTIFY_ADMIN_ORDERS_UPDATE_ORDER_START':
                $this->updateMultiShipOrders((int)$p1);
                break;
                
            case 'NOTIFY_ADMIN_ORDERS_EDIT_BEGIN':
                if ($this->isMultiShipOrder($p1)) {
                }
                break;
                
            case 'NOTIFY_ADMIN_ORDERS_EXTRA_STATUS_INPUTS':
                $this->addMultiShipStatusFields($p1, $p2);
                break;

            case 'NOTIFY_ADMIN_ORDERS_CONTENT_UNDER_PRODUCTS':
                $p2 .= $this->getMultiShipProductsContent((int)($p1['oID'] ?? 0));
                break;
      
            default:
                break;
        }
        $this->eventID = '';
    }
  
    public function isMultiShipOrder($order_id) 
    {
        $check = $GLOBALS['db']->Execute(
            "SELECT orders_multiship_id 
               FROM " . TABLE_ORDERS_MULTISHIP . " 
              WHERE orders_id = " . (int)$order_id . " 
              LIMIT 1"
        );
        return !$check->EOF;
    }
    
    protected function updateMultiShipOrders($oID)
    {
        $suborder_changed = false;

        if (isset($_POST['multiship_status']) && is_array($_POST['multiship_status']) && is_array($_POST['multiship_current_status'])) {
            foreach ($_POST['multiship_status'] as $multiship_id => $multiship_status) {
                $multiship_id = (int)$multiship_id;
                $multiship_status = (int)$multiship_status;
                $current_status = (isset($_POST['multiship_current_status'][$multiship_id])) ? (int)$_POST['multiship_current_status'][$multiship_id] : false;
                if ($current_status !== false && $multiship_status != $current_status) {
                    if ($GLOBALS['comments'] != '') {
                        $GLOBALS['comments'] .= "\n";
                    }
                    $GLOBALS['comments'] .= sprintf(MULTISHIP_SUBORDER_STATUS_CHANGED, zen_db_prepare_input($_POST['multiship_shipping_name'][$multiship_id]), $GLOBALS['orders_status_array'][$current_status], $GLOBALS['orders_status_array'][$multiship_status]);

                    $GLOBALS['db']->Execute(
                        "UPDATE " . TABLE_ORDERS_MULTISHIP . "
                            SET orders_status = $multiship_status,
                                last_modified = now()
                          WHERE orders_multiship_id = $multiship_id
                            AND orders_id = $oID
                          LIMIT 1"
                    );
                    $suborder_changed = true;
                }
            }
        }

        // -----
        // Make sure a sub-order change is actually recorded.
        //
        // The UPDATEs above have already run by the time core decides whether anything
        // happened, and that decision does not consider them. zen_update_orders_history()
        // proceeds only when
        //     ($orders_new_status != -1 && $orders_current_status != $orders_new_status) || !empty($email_message)
        // (functions_osh_update.php:87), and $email_message is populated only when
        // $email_include_message is true -- which orders.php:266 takes from the "append
        // comments to email" checkbox. Appending to $GLOBALS['comments'] therefore counts for
        // nothing on its own.
        //
        // So an admin who changed only recipients' statuses, leaving the order's own status
        // alone, got "Warning: Nothing to change. The order was not updated." while the
        // sub-orders had in fact been changed: no orders_status_history row, no record of who
        // changed what or when, and a message stating the opposite of what happened.
        //
        // Setting this makes the comment count, so core writes the history row it would
        // otherwise skip and reports success.
        //
        // It does have one visible consequence, and it is deliberate. If the admin ticked
        // "notify customer" but not "append comments", the email will now carry the
        // sub-order lines. That is the customer being told their delivery's status changed,
        // which is the point of changing it -- and with "notify customer" unticked no email
        // is sent either way, since that is gated separately on $_POST['notify'].
        //
        if ($suborder_changed) {
            $GLOBALS['email_include_message'] = true;
        }
    }
    
    protected function addMultiShipStatusFields($order, &$extra_status_fields)
    {
        if (!empty($order->info['is_multiship_order'])) {
            $orders_statuses = $this->getOrderStatusPulldownList();
            foreach ($order->info['multiship_info'] as $multiship_id => $multiship_info) {
                $hidden_fields = zen_draw_hidden_field("multiship_current_status[$multiship_id]", $multiship_info['info']['orders_status']);
                $hidden_fields .= zen_draw_hidden_field("multiship_shipping_name[$multiship_id]", $multiship_info['info']['name']);
                $extra_status_fields[] = array(
                    'label' => array(
                        'text' => sprintf(MULTISHIP_SUBORDER_STATUS, '<em>' . zen_output_string_protected($multiship_info['info']['name']) . '</em>'),
                        'parms' =>  'style="font-weight: 700;"'
                    ),
                    'input' => zen_draw_pull_down_menu("multiship_status[$multiship_id]", $orders_statuses, $multiship_info['info']['orders_status'], 'class="form-control"') . $hidden_fields
                );
            }
        }
    }

    // -----
    // Renders the per-address product breakdown for the order-detail page.
    //
    // includes/modules/multiship_orders_products.php echoes its markup rather than returning
    // it -- it was written to be included inline by a patched orders.php -- so it is buffered
    // here instead of being rewritten. Keeping it echo-based also keeps it identical in shape
    // to invoice_multiship.php and packingslip_multiship.php, which are still included the
    // ordinary way by this plugin's own admin pages.
    //
    // The module reads $order, $oID, $db and $currencies from its enclosing scope. $oID
    // arrives with the notification; the rest are admin globals, established well before the
    // products table this content sits beneath is rendered.
    //
    // Path is relative to this file rather than DIR_WS_MODULES: the module lives inside the
    // plugin, and nothing in the admin resolves arbitrary plugin includes by name.
    //
    protected function getMultiShipProductsContent(int $oID): string
    {
        $order = $GLOBALS['order'] ?? null;
        if ($oID <= 0 || !is_object($order) || empty($order->info['multiship_info'])) {
            return '';
        }

        $module = __DIR__ . '/../../modules/multiship_orders_products.php';
        if (!file_exists($module)) {
            return '';
        }

        $db = $GLOBALS['db'];
        $currencies = $GLOBALS['currencies'];

        ob_start();
        include $module;
        return (string)ob_get_clean();
    }

    // -----
    // The order-status list in the shape zen_draw_pull_down_menu() wants -- an array of
    // ['id' => .., 'text' => ..].
    //
    // This used to read $GLOBALS['orders_statuses']. Zen Cart 2.x builds that list in
    // zen_getOrdersStatuses(), and orders.php unpacks only the 'orders_status_array' member
    // (an id => name map, the wrong shape) while leaving 'orders_statuses' behind --
    // invoice.php and packingslip.php unpack it, orders.php does not. So the global was
    // never set on the one page this runs on, and the pull-down was handed null: an
    // undefined-variable warning followed by "foreach() argument must be of type
    // array|object" from inside html_output.php, once per sub-order.
    //
    // Asking for the list directly removes the dependency on which admin page happens to
    // have unpacked what. The fallback covers a v2.0.0 store predating the helper.
    //
    protected function getOrderStatusPulldownList(): array
    {
        if (function_exists('zen_getOrdersStatuses')) {
            $statuses = zen_getOrdersStatuses();
            if (!empty($statuses['orders_statuses'])) {
                return $statuses['orders_statuses'];
            }
        }

        $orders_statuses = [];
        $status_query = $GLOBALS['db']->Execute(
            "SELECT orders_status_id, orders_status_name
               FROM " . TABLE_ORDERS_STATUS . "
              WHERE language_id = " . (int)$_SESSION['languages_id'] . "
           ORDER BY orders_status_id"
        );
        foreach ($status_query as $status) {
            $orders_statuses[] = [
                'id' => $status['orders_status_id'],
                'text' => $status['orders_status_name'] . ' [' . $status['orders_status_id'] . ']',
            ];
        }
        return $orders_statuses;
    }


    protected function logError($message) 
    {
        $event_info = ($this->eventID !== '') ? (' (' . $this->eventID . ')') : '';
        throw new \RuntimeException($event_info . ': ' . $message);
    }

    protected function multishipMarker()
    {
        return '<span role="img" aria-label="' . zen_output_string_protected(TEXT_MULTISHIP_ORDER) . '" title="' . zen_output_string_protected(TEXT_MULTISHIP_ORDER) . '" style="display:inline-block;width:10px;height:10px;border-radius:50%;background:#1b4f9c"></span>';
    }
}
