<?php
/**
 * Empties a value and reports it. The anonymizer uses it for datatypes
 * without a handler and for project handlers that cannot be loaded; a rule
 * file can also name it explicitly:
 * `DatatypeHandler[mydatatype]=expMcpDatasetEmptyHandler`.
 */
class expMcpDatasetEmptyHandler extends expMcpDatasetHandlerBase
{
    /** @var string */
    private $code;

    /** @var string */
    private $message;

    /**
     * @param string $code    note code for the report
     * @param string $message fixed wording for the report
     */
    public function __construct( $code = 'emptied', $message = 'value emptied by expMcpDatasetEmptyHandler' )
    {
        $this->code    = (string)$code;
        $this->message = (string)$message;
    }

    public function datatypes()
    {
        return array();
    }

    public function anonymize( expMcpDatasetValue $value, expMcpDatasetContext $context )
    {
        return $this->emptied( $value, $this->code, $this->message );
    }
}
