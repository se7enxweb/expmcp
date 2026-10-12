<?php
/**
 * exp_commerce — the shop: orders, one order with its items and status
 * history, product classes, currencies, VAT types.
 *
 * Read-only. Customer data is personal data: the e-mail address, the
 * account name and the account information (address, phone) of an order
 * are redacted while [Privacy] RedactPersonalData is on (default), the
 * account information is never sent as the raw XML it is stored as, and
 * the user of an order is given by id only.
 */
class expMcpCommerceTool extends expMcpToolBase
{
    const ACTIONS = array( 'orders', 'order', 'products', 'currencies', 'vat', 'status_history' );

    public static function description()
    {
        return 'The shop. "orders" lists orders, newest first (status_id filter, archived); "order" one order with '
             . 'totals and items (order_id); "status_history" the status changes of an order (order_id); "products" '
             . 'the content classes with a price attribute and how many objects each has; "currencies" and "vat" '
             . 'the currencies and VAT types. Customer data (e-mail, name, address) is redacted unless '
             . '[Privacy] RedactPersonalData=false.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'    => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'Default "orders".' ),
                'order_id'  => array( 'type' => 'integer', 'description' => 'order/status_history: the order id.' ),
                'status_id' => array( 'type' => 'integer', 'description' => 'orders: only orders in this status.' ),
                'archived'  => array( 'type' => 'boolean', 'description' => 'orders: archived orders instead of active ones.' ),
                'limit'     => array( 'type' => 'integer', 'description' => 'Rows per page.' ),
                'offset'    => array( 'type' => 'integer', 'description' => 'Rows to skip.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $order_id = null, $status_id = null, $archived = null, $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $order_id, $status_id, $archived, $limit, $offset ) {
            if ( !self::featureAvailable( 'shop' ) )
            {
                return $this->unavailable( 'the shop (eZOrder)', 'The shop' );
            }
            $limit  = $this->clampLimit( $limit );
            $offset = max( 0, (int)$offset );
            switch ( $action ?? 'orders' )
            {
                case 'orders':
                    return $this->orders( $status_id, (bool)$archived, $limit, $offset );
                case 'order':
                    return $this->order( $order_id );
                case 'status_history':
                    return $this->statusHistory( $order_id );
                case 'products':
                    return $this->products();
                case 'currencies':
                    return $this->currencies();
                case 'vat':
                    return $this->vat();
                default:
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => self::ACTIONS );
            }
        } );
    }

    private function exportOrder( eZOrder $order, $full = false )
    {
        $row = array(
            'id'          => (int)$order->attribute( 'id' ),
            'order_nr'    => (int)$order->attribute( 'order_nr' ),
            'created'     => (int)$order->attribute( 'created' ),
            'status_id'   => (int)$order->attribute( 'status_id' ),
            'status_name' => (string)$order->attribute( 'status_name' ),
            'is_archived' => (bool)$order->attribute( 'is_archived' ),
            'user_id'     => (int)$order->attribute( 'user_id' ),
            'total_ex_vat'  => (float)$order->attribute( 'total_ex_vat' ),
            'total_inc_vat' => (float)$order->attribute( 'total_inc_vat' ),
            'account_identifier' => (string)$order->attribute( 'account_identifier' ),
            'email'        => (string)$order->attribute( 'email' ),
            'account_name' => (string)$order->attribute( 'account_name' ),
        );

        if ( $full )
        {
            $items = array();
            foreach ( (array)$order->attribute( 'product_items' ) as $item )
            {
                $items[] = array(
                    'id'                  => (int)$item['id'],
                    'node_id'             => (int)$item['node_id'],
                    'object_name'         => (string)$item['object_name'],
                    'item_count'          => (int)$item['item_count'],
                    'price_ex_vat'        => (float)$item['price_ex_vat'],
                    'price_inc_vat'       => (float)$item['price_inc_vat'],
                    'vat_value'           => (float)$item['vat_value'],
                    'discount_percent'    => (float)$item['discount_percent'],
                    'total_price_inc_vat' => (float)$item['total_price_inc_vat'],
                );
            }
            $row['items'] = $items;
            $info = $order->attribute( 'account_information' );
            $row['account_information'] = is_array( $info ) ? $info : array();
        }

        // The account information holds the customer's address under keys
        // that differ per account handler; everything in it counts as
        // personal data.
        if ( $this->redacting() )
        {
            if ( isset( $row['account_information'] ) && $row['account_information'] !== array() )
            {
                $row['account_information'] = array_fill_keys( array_keys( $row['account_information'] ), '[redacted]' );
            }
            $row = $this->redact( $row, array_merge( self::PERSONAL_KEYS, array( 'account_name' ) ) );
        }

        return $row;
    }

    private function orders( $statusId, $archived, $limit, $offset )
    {
        $show  = $archived ? eZOrder::SHOW_ARCHIVED : eZOrder::SHOW_NORMAL;
        if ( $statusId !== null )
        {
            $conds = array( 'is_temporary' => 0, 'is_archived' => $archived ? 1 : 0, 'status_id' => (int)$statusId );
            $total = (int)eZPersistentObject::count( eZOrder::definition(), $conds );
            $list  = (array)eZPersistentObject::fetchObjectList( eZOrder::definition(), null, $conds, array( 'created' => 'desc' ),
                                                                 array( 'offset' => $offset, 'length' => $limit ), true );
        }
        else
        {
            $total = (int)eZOrder::activeCount( $show );
            $list  = (array)eZOrder::active( true, $offset, $limit, 'created', 'desc', $show );
        }
        $rows = array();
        foreach ( $list as $order )
        {
            if ( $order instanceof eZOrder )
            {
                $rows[] = $this->exportOrder( $order );
            }
        }

        return $this->page( $rows, $total, $offset, $limit ) + array( 'redacted' => $this->redacting() );
    }

    private function order( $orderId )
    {
        if ( $orderId === null )
        {
            return array( 'error' => '"order" needs order_id.', 'hint' => 'action "orders" lists them.' );
        }
        $order = eZOrder::fetch( (int)$orderId );
        if ( !$order instanceof eZOrder || $order->attribute( 'is_temporary' ) )
        {
            return array( 'error' => "There is no order {$orderId}." );
        }

        return $this->exportOrder( $order, true ) + array( 'redacted' => $this->redacting() );
    }

    private function statusHistory( $orderId )
    {
        if ( $orderId === null )
        {
            return array( 'error' => '"status_history" needs order_id.' );
        }
        $rows = array();
        foreach ( (array)eZOrderStatusHistory::fetchListByOrder( (int)$orderId, false ) as $row )
        {
            $rows[] = array(
                'status_id'   => (int)$row['status_id'],
                'status_name' => (string)( $row['status_name'] ?? '' ),
                'modified'    => (int)$row['modified'],
                'modifier_id' => (int)$row['modifier_id'],
            );
        }

        return array( 'order_id' => (int)$orderId, 'total' => count( $rows ), 'history' => $rows );
    }

    private function products()
    {
        $out = array();
        foreach ( array( 'ezprice', 'ezmultiprice' ) as $datatype )
        {
            foreach ( (array)eZContentClassAttribute::fetchFilteredList( array( 'data_type_string' => $datatype, 'version' => 0 ) ) as $attribute )
            {
                $class = eZContentClass::fetch( (int)$attribute->attribute( 'contentclass_id' ) );
                if ( !$class instanceof eZContentClass )
                {
                    continue;
                }
                $out[] = array(
                    'class_id'         => (int)$class->attribute( 'id' ),
                    'class_identifier' => (string)$class->attribute( 'identifier' ),
                    'price_attribute'  => (string)$attribute->attribute( 'identifier' ),
                    'datatype'         => $datatype,
                    'objects'          => (int)eZPersistentObject::count( eZContentObject::definition(),
                                                                           array( 'contentclass_id' => (int)$class->attribute( 'id' ), 'status' => eZContentObject::STATUS_PUBLISHED ) ),
                );
            }
        }

        return array( 'total' => count( $out ), 'product_classes' => $out );
    }

    private function currencies()
    {
        $out = array();
        foreach ( (array)eZCurrencyData::fetchList( null, false ) as $row )
        {
            $out[] = array(
                'code'        => (string)$row['code'],
                'symbol'      => (string)$row['symbol'],
                'locale'      => (string)$row['locale'],
                'status'      => (int)$row['status'],
                'auto_rate'   => (float)$row['auto_rate_value'],
                'custom_rate' => (float)$row['custom_rate_value'],
                'rate_factor' => (float)$row['rate_factor'],
            );
        }

        return array( 'total' => count( $out ), 'currencies' => $out );
    }

    private function vat()
    {
        $out = array();
        foreach ( (array)eZVatType::fetchList( true ) as $vat )
        {
            $out[] = array(
                'id'         => (int)$vat->attribute( 'id' ),
                'name'       => (string)$vat->attribute( 'name' ),
                'percentage' => (float)$vat->attribute( 'percentage' ),
                'dynamic'    => (int)$vat->attribute( 'id' ) === -1,
            );
        }

        return array( 'total' => count( $out ), 'vat_types' => $out );
    }
}
