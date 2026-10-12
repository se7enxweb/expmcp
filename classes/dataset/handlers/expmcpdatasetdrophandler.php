<?php
/**
 * Datatypes that are never exported: user accounts (ezuser: login, e-mail,
 * password hash), INI settings (ezinisetting writes into the target's
 * settings on publish), packages (ezpackage) and subtree subscriptions
 * (ezsubtreesubscription: per-user notification state). The value is
 * dropped with a warning, also when Keep[] names it.
 */
class expMcpDatasetDropHandler extends expMcpDatasetHandlerBase
{
    const TYPES = array( 'ezuser', 'ezinisetting', 'ezpackage', 'ezsubtreesubscription' );

    public function datatypes()
    {
        return self::TYPES;
    }

    public function anonymize( expMcpDatasetValue $value, expMcpDatasetContext $context )
    {
        return $value
            ->withDropped( 'datatype ' . $value->datatype() . ' is never exported' )
            ->withNote( 'warning', 'not-exported', 'datatype ' . $value->datatype() . ' is never exported' );
    }
}
