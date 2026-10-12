<?php
/**
 * Default-deny anonymization of attribute values.
 *
 * Every value is replaced unless the positive list `[Anonymize] Keep[]`
 * keeps it. The order of decisions per value:
 *
 *   1. Datatypes that are never exported (expMcpDatasetDropHandler::TYPES:
 *      ezuser, ezinisetting, ezpackage, ezsubtreesubscription) are dropped,
 *      whatever Keep[] says.
 *   2. Keep[class/attribute] (always, seeds-only, node:<ids>) keeps the value
 *      in clear text. Structural handlers (STRUCTURAL: relations) still run,
 *      because a relation to an object outside the dataset cannot be
 *      imported.
 *   3. The handler registered for the datatype anonymizes it. Project
 *      handlers (`DatatypeHandler[<datatype>]=<Class>`, context setting
 *      `datatype_handlers`) override the built-in ones.
 *   4. No handler, an unloadable project handler, a handler that throws or
 *      returns something else: the value is emptied and reported. The run
 *      does not abort.
 *
 * Every value that leaves unchanged is recorded as clear text in the
 * context (and the attached report), every handler note is forwarded with
 * the value's location.
 *
 * Deterministic: handlers draw all randomness from the context, which
 * derives it from the seed and "<class>/<attribute>/<object>/<language>".
 *
 * Kernel-free.
 */
class expMcpDatasetAnonymizer
{
    /** Datatypes whose handler runs even for values kept by Keep[]. */
    const STRUCTURAL = array( 'ezobjectrelation', 'ezobjectrelationlist' );

    /** @var expMcpDatasetContext */
    private $context;

    /** @var array<string, expMcpDatasetHandler|null> datatype => handler; null = configured but unloadable */
    private $handlers = array();

    /** @var array<string, string> datatype => why its project handler is unusable */
    private $unusable = array();

    /**
     * @param expMcpDatasetContext       $context
     * @param expMcpDatasetHandler[]|null $handlers null: the built-in set (defaultHandlers())
     */
    public function __construct( expMcpDatasetContext $context, ?array $handlers = null )
    {
        $this->context = $context;
        foreach ( $handlers === null ? self::defaultHandlers() : $handlers as $handler )
        {
            $this->register( $handler );
        }
        foreach ( (array)$context->setting( 'datatype_handlers', array() ) as $datatype => $class )
        {
            $this->registerClass( (string)$datatype, (string)$class );
        }
    }

    /**
     * The built-in handlers.
     *
     * @return expMcpDatasetHandler[]
     */
    public static function defaultHandlers()
    {
        return array(
            new expMcpDatasetTextHandler(),
            new expMcpDatasetXmlTextHandler(),
            new expMcpDatasetEmailHandler(),
            new expMcpDatasetUrlHandler(),
            new expMcpDatasetAuthorHandler(),
            new expMcpDatasetMatrixHandler(),
            new expMcpDatasetKeywordHandler(),
            new expMcpDatasetBinaryHandler(),
            new expMcpDatasetImageHandler(),
            new expMcpDatasetKeepHandler(),
            new expMcpDatasetRelationHandler(),
            new expMcpDatasetDropHandler(),
        );
    }

    /**
     * Register a handler for its datatypes() or for the given ones.
     *
     * @param expMcpDatasetHandler $handler
     * @param string[]|null        $datatypes
     */
    public function register( expMcpDatasetHandler $handler, ?array $datatypes = null )
    {
        foreach ( $datatypes === null ? $handler->datatypes() : $datatypes as $datatype )
        {
            $this->handlers[(string)$datatype] = $handler;
            unset( $this->unusable[(string)$datatype] );
        }
    }

    /**
     * Register a project handler by class name. A class that does not load,
     * does not implement expMcpDatasetHandler or cannot be constructed
     * without arguments makes the datatype "unusable": its values are
     * emptied and reported.
     *
     * @param string $datatype
     * @param string $class
     * @return bool whether the handler is usable
     */
    public function registerClass( $datatype, $class )
    {
        $reason = null;
        if ( $class === '' || !class_exists( $class ) )
        {
            $reason = 'handler class not found';
        }
        elseif ( !in_array( 'expMcpDatasetHandler', class_implements( $class ), true ) )
        {
            $reason = 'handler class does not implement expMcpDatasetHandler';
        }
        else
        {
            try
            {
                $handler = new $class();
            }
            catch ( Throwable $e )
            {
                $reason = 'handler class cannot be constructed';
            }
        }
        if ( $reason !== null )
        {
            $this->handlers[$datatype] = null;
            $this->unusable[$datatype] = $reason;
            $this->context->note( 'error', 'handler-unusable', 'DatatypeHandler[' . $datatype . ']', $reason );

            return false;
        }
        $this->register( $handler, array( $datatype ) );

        return true;
    }

    /**
     * @param string $datatype
     * @return expMcpDatasetHandler|null
     */
    public function handlerFor( $datatype )
    {
        return $this->handlers[(string)$datatype] ?? null;
    }

    /** @return expMcpDatasetContext */
    public function context()
    {
        return $this->context;
    }

    /**
     * Anonymize one value.
     *
     * @param expMcpDatasetValue $value
     * @return expMcpDatasetValue
     */
    public function anonymize( expMcpDatasetValue $value )
    {
        $datatype = $value->datatype();
        $before = count( $value->notes() );

        if ( in_array( $datatype, expMcpDatasetDropHandler::TYPES, true ) )
        {
            $result = $this->run( new expMcpDatasetDropHandler(), $value );
        }
        elseif ( ( $keep = $this->context->keepReason( $value ) ) !== null )
        {
            $handler = $this->handlerFor( $datatype );
            $result = ( $handler !== null && in_array( $datatype, self::STRUCTURAL, true ) )
                ? $this->run( $handler, $value )
                : $value;
            $result = $result->withClearText( $keep );
        }
        else
        {
            $handler = $this->handlerFor( $datatype );
            if ( $handler === null )
            {
                $reason = isset( $this->unusable[$datatype] )
                    ? 'handler for ' . $datatype . ' unusable, value emptied'
                    : 'no handler for datatype ' . $datatype . ', value emptied';
                $result = $this->run( new expMcpDatasetEmptyHandler( isset( $this->unusable[$datatype] ) ? 'handler-unusable' : 'unknown-datatype', $reason ), $value );
            }
            else
            {
                $result = $this->run( $handler, $value );
            }
        }

        if ( $result->isClearText() && !$result->isDropped() )
        {
            $this->context->recordClearText( $value->classIdentifier(), $value->attributeIdentifier(), (string)$result->clearTextReason() );
        }
        foreach ( array_slice( $result->notes(), $before ) as $note )
        {
            $this->context->note( $note['level'], $note['code'], $value->location(), $note['message'] );
        }

        return $result;
    }

    /**
     * Run a handler; a failure empties the value instead of aborting.
     */
    private function run( expMcpDatasetHandler $handler, expMcpDatasetValue $value )
    {
        try
        {
            $result = $handler->anonymize( $value, $this->context );
            if ( $result instanceof expMcpDatasetValue )
            {
                return $result;
            }
            $message = 'handler ' . get_class( $handler ) . ' returned no value, value emptied';
        }
        catch ( Throwable $e )
        {
            $message = 'handler ' . get_class( $handler ) . ' failed (' . get_class( $e ) . '), value emptied';
        }

        return ( new expMcpDatasetEmptyHandler( 'handler-failed', $message ) )->anonymize( $value, $this->context );
    }
}
