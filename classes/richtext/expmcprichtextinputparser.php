<?php
/**
 * The Online Editor's input parser, unchanged in what it produces, with two
 * additions for expMcpRichTextConverter:
 *
 *  - every error the parser raises through handleError() is also recorded
 *    with its type (syntax, schema, data), so the converter can tell them
 *    apart from the plain messages the publish handlers add (a link target
 *    that does not exist, an invalid e-mail address);
 *  - in dry-run mode no link reaches eZURL::registerURL() (which inserts
 *    a row into ezurl): every href the parent would not resolve as
 *    ezobject://, eznode:// or #anchor is checked here the way the parent
 *    checks it (script URLs, e-mail addresses: same messages, href removed)
 *    and is not registered. Such a link then carries no url_id, so the XML
 *    of a dry run must not be stored.
 *
 * Loaded only when eZOEInputParser exists (the ezoe extension is active).
 */
class expMcpRichTextInputParser extends eZOEInputParser
{
    /** @var list<array{type: int, message: string}> */
    public $typedErrors = array();

    /** @var bool */
    public $dryRun = false;

    /**
     * Set to false by the parent's link handler (script URL, invalid
     * e-mail address); declared here because the parent assigns it without
     * declaring it.
     */
    public $isInputValid = true;

    function handleError( $type, $message )
    {
        if ( $type & $this->DetectErrorLevel )
        {
            $this->typedErrors[] = array( 'type' => (int)$type, 'message' => (string)$message );
        }
        parent::handleError( $type, $message );
    }

    function publishHandlerLink( $element, &$params )
    {
        if ( $this->dryRun )
        {
            $href = (string)$element->getAttribute( 'href' );
            // exactly the cases the parent resolves without eZURL::registerURL()
            // (its checks are case-sensitive on the scheme and numeric for
            // ezobject://); everything else the parent would register as an URL
            $resolvedByParent = $href === ''
                || strpos( $href, '#' ) === 0
                || ( strpos( $href, 'ezobject' ) === 0 && preg_match( "@^ezobject://([0-9]+)/?(#.+)?@i", $href ) )
                || ( strpos( $href, 'eznode' ) === 0 && preg_match( "@^eznode://([^#]+)(#.+)?@i", $href ) );
            if ( !$resolvedByParent )
            {
                return $this->checkExternalLink( $element, $href );
            }
        }
        return parent::publishHandlerLink( $element, $params );
    }

    /**
     * The parent's branch for external URLs (eZOEInputParser::publishHandlerLink()),
     * with the same checks, messages and consequences, but without
     * registering the URL.
     */
    private function checkExternalLink( DOMElement $element, string $href )
    {
        $temp = explode( '#', $href );
        $url  = $temp[0];
        if ( isset( $temp[1] ) )
        {
            $anchorName = $temp[1];
        }
        if ( $url )
        {
            if ( preg_match( "/^(java|vb)script:.*/i", $url ) )
            {
                $this->isInputValid = false;
                $this->Messages[] = "Using scripts in links is not allowed, '$url' has been removed";
                $element->removeAttribute( 'href' );
                return null;
            }
            if ( preg_match( "/^mailto:([^.][a-z0-9!#\$%&'*+-\/=?`{|}~^]+@([a-z0-9.-]+))/i", $url, $mailAddr )
                 && !eZMail::validate( $mailAddr[1] ) )
            {
                $this->isInputValid = false;
                $this->Messages[] = ezpI18n::tr( 'kernel/classes/datatypes/ezxmltext', "Invalid e-mail address: '%1'",
                                                 false, array( $mailAddr[1] ) );
                $element->removeAttribute( 'href' );
                return null;
            }
        }
        if ( $url )
        {
            // A URL that is already registered gets its url_id, read only,
            // so a dry run compares equal to what a real run would store;
            // an unregistered URL keeps no url_id and compares as changed.
            $url = str_replace( array( '&amp;', '%28', '%29' ), array( '&', '(', ')' ), $url );
            // byte-exact where the kernel has it (registerURL() then looks up the same way): fetchByUrl() compares
            // with the collation of the column and may return a row with another spelling
            $registered = method_exists( 'eZURL', 'fetchExactByUrl' ) ? eZURL::fetchExactByUrl( $url ) : eZURL::fetchByUrl( $url );
            if ( $registered instanceof eZURL )
            {
                $element->setAttribute( 'url_id', $registered->attribute( 'id' ) );
            }
        }
        if ( isset( $anchorName ) && $anchorName )
        {
            $element->setAttribute( 'anchor_name', $anchorName );
        }
        return null;
    }
}
