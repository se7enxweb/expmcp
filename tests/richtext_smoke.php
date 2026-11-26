<?php
/**
 * Live check of expMcpRichTextConverter against the kernel's own XML text
 * parser (the Online Editor's eZOEInputParser) and the schema of a running
 * siteaccess. The Markdown, sanitizer and adapter steps have kernel-free
 * unit tests; this script covers the step those cannot: HTML to ezxml.
 *
 * Read only: every conversion runs as a dry run, so no external URL is
 * registered in ezurl; links to ezobject://ID / eznode://ID and embeds are
 * looked up (read). Nothing is stored.
 *
 * Run from the installation root:
 *
 *   php extension/expmcp/tests/richtext_smoke.php -s <siteaccess> [--verbose]
 *
 * The cases assume the custom tags of the kernel default content.ini
 * (quote, strike, sub, sup) plus underline; a case whose tag is not enabled
 * in the siteaccess is reported as a warning instead and fails here.
 * Exit code 0 when every check passed, 1 otherwise.
 */

require_once 'autoload.php';

$cli    = eZCLI::instance();
$script = eZScript::instance( array( 'description' => 'expmcp rich text converter smoke test',
                                     'use-session' => false,
                                     'use-modules' => true,
                                     'use-extensions' => true ) );
$script->startup();
$options = $script->getOptions( '[verbose]', '', array( 'verbose' => 'Print the XML of every case' ) );
$script->initialize();

require_once dirname( __DIR__ ) . '/classes/expmcprichtextconverter.php';

$cli->output( 'siteaccess: ' . $script->usedSiteAccess() . ', database: ' . eZDB::instance()->DB );

// An object and a node that exist in every installation: the anonymous user and the root node.
$objectID = (int)eZINI::instance()->variable( 'UserSettings', 'AnonymousUserID' );
$nodeID   = 2;

/**
 * Each case: format, input, substrings the XML must contain, substrings it
 * must not contain, substrings expected in warnings, substrings expected in
 * errors (then the XML must be null).
 */
$cases = array(
    'markdown structure' => array( 'markdown',
        "# Title ä 😀\n\nText with *em*, **strong** and a [link](https://example.org/?a=1&b=2#frag \"T\").  \nNext line.\n\n"
        . "- one\n- two\n  - nested\n    1. deep\n\n> quoted **bold**\n\n```\nif (\$a < \$b && \$c) {}\n  indented\n```\n\n"
        . "| A | B |\n|---|---|\n| 1 | [x](eznode://$nodeID) |\n\nH<sub>2</sub>O x<sup>2</sup> <u>u</u> <del>gone</del>",
        array( '<header>Title ä 😀</header>', '<emphasize>em</emphasize>', '<strong>strong</strong>', 'anchor_name="frag"',
               'xhtml:title="T"', '<line', 'Next line.', '<ul><li>', '<ol><li>', 'deep', '<custom name="quote">',
               "<literal>if (\$a &lt; \$b &amp;&amp; \$c) {}\n  indented</literal>", '<table><tr><th>', "node_id=\"$nodeID\"",
               '<custom name="sub">2</custom>', '<custom name="sup">2</custom>', '<custom name="underline">u</custom>',
               '<custom name="strike">gone</custom>' ),
        array( '<code', 'children_required' ), array(), array() ),

    'html umlauts, emoji, entities' => array( 'html',
        '<p>Grüße ÄÖÜß 😀 👍🏽 &copy; &#x1F389; a&nbsp;b &lt;tag&gt; &amp;</p>',
        array( 'Grüße ÄÖÜß 😀 👍🏽 © 🎉', '&lt;tag&gt; &amp;' ), array(), array(), array() ),

    'unclosed html' => array( 'html', '<p>One <b>bold <i>both<p>two<ul><li>a<li>b',
        array( '<strong>bold <emphasize>both</emphasize></strong>', '<paragraph>two</paragraph>', '<li><paragraph', '>b</paragraph>' ),
        array(), array(), array() ),

    'sanitizer' => array( 'html', '<script>alert(1)</script><p onclick="x()">a <a href="javascript:alert(1)">b</a> <iframe src="x"></iframe>c</p>',
        array( '<paragraph>a b c</paragraph>' ), array( 'alert', 'onclick' ),
        array( '<script> (1)', 'event handler', 'scheme "javascript:"' ), array() ),

    'internal links and embeds' => array( 'markdown',
        "[n](/content/view/full/$nodeID) [o](ezobject://$objectID) [a](#top) ![e](ezobject://$objectID)",
        array( "<link node_id=\"$nodeID\">n</link>", "<link object_id=\"$objectID\">o</link>", '<link anchor_name="top">a</link>',
               "<embed view=\"embed\" object_id=\"$objectID\"/>" ), array(), array(), array() ),

    'missing link target' => array( 'markdown', '[gone](ezobject://999999999)', array(), array(), array(), array( '999999999' ) ),

    'missing embed' => array( 'markdown', '![gone](eznode://999999999)', array(), array(), array(), array( 'node(s) that do not exist: 999999999' ) ),

    'what ezxml cannot hold' => array( 'markdown', "a `code`\n\n---\n\n![pic](https://example.org/p.png)\n\n3. three\n\n- ## heading in list",
        array( 'a code', '<link>pic</link>', '<strong>heading in list</strong>' ), array( 'p.png' ),
        array( 'inline code', 'horizontal rule', 'turned into a link', 'start at 1', 'bold paragraph' ), array() ),

    'internal link scheme in any case' => array( 'html', "<p><a href=\"EZOBJECT://$objectID#top\">o</a> <a href=\"EzNode://$nodeID\">n</a></p>",
        array( "object_id=\"$objectID\"", 'anchor_name="top"', "node_id=\"$nodeID\"" ), array( 'url_id' ), array(), array() ),

    'invalid internal link' => array( 'html', '<p><a href="ezobject://abc">x</a></p>', array(), array(), array(), array( 'Invalid internal link' ) ),

    'invalid e-mail address' => array( 'html', '<p><a href="mailto:joe@example">m</a></p>', array(), array(), array(), array( 'joe@example' ) ),

    'nesting too deep' => array( 'html', str_repeat( '<div>', 300 ) . 'deep text' . str_repeat( '</div>', 300 ),
        array(), array(), array(), array( 'HTML parser stopped' ) ),

    'unclosed script swallows text' => array( 'html', '<p>kept</p><script>x <p>lost</p>', array(), array(), array(), array( 'was lost' ) ),

    'html5 entities' => array( 'html', '<p>&check; &NotExists; &colon;</p>', array( '✓ ∄ :' ), array(), array(), array() ),

    'empty input' => array( 'markdown', '', array( '<section' ), array( '<paragraph' ), array( 'no content' ), array() ),

    'empty elements' => array( 'html', '<h1></h1><p> </p><p>kept</p>', array( '<paragraph>kept</paragraph>' ), array(), array(), array() ),
);

$urlRows = static function ()
{
    $rows = eZDB::instance()->arrayQuery( 'SELECT COUNT(*) AS c FROM ezurl' );
    return (int)$rows[0]['c'];
};
$urlRowsBefore = $urlRows();

$failed = 0;
foreach ( $cases as $name => $case )
{
    list( $format, $input, $contains, $notContains, $warningsExpected, $errorsExpected ) = $case;
    $result = expMcpRichTextConverter::convert( $input, $format, 'ezxmltext', array( 'dry_run' => true ) );
    $problems = array();

    if ( $errorsExpected )
    {
        if ( $result['xml'] !== null )
        {
            $problems[] = 'expected errors, got XML';
        }
        foreach ( $errorsExpected as $needle )
        {
            if ( strpos( implode( "\n", $result['errors'] ), $needle ) === false )
            {
                $problems[] = "no error containing \"$needle\"";
            }
        }
    }
    else
    {
        if ( $result['errors'] )
        {
            $problems[] = 'unexpected errors: ' . implode( ' | ', $result['errors'] );
        }
        $xml = (string)$result['xml'];
        foreach ( $contains as $needle )
        {
            if ( strpos( $xml, $needle ) === false )
            {
                $problems[] = "XML lacks \"$needle\"";
            }
        }
        foreach ( $notContains as $needle )
        {
            if ( strpos( $xml, $needle ) !== false )
            {
                $problems[] = "XML contains \"$needle\"";
            }
        }
        if ( $xml !== '' )
        {
            $dom = new DOMDocument();
            if ( !@$dom->loadXML( $xml ) )
            {
                $problems[] = 'XML is not well-formed';
            }
        }
    }
    foreach ( $warningsExpected as $needle )
    {
        if ( strpos( implode( "\n", $result['warnings'] ), $needle ) === false )
        {
            $problems[] = "no warning containing \"$needle\"";
        }
    }

    if ( $problems )
    {
        $failed++;
        $cli->error( "FAIL $name: " . implode( '; ', $problems ) );
        $cli->output( '  warnings: ' . implode( ' | ', $result['warnings'] ) );
        $cli->output( '  xml: ' . (string)$result['xml'] );
    }
    else
    {
        $cli->output( "ok   $name" );
    }
    if ( $options['verbose'] )
    {
        $cli->output( '  xml: ' . (string)$result['xml'] );
        $cli->output( '  warnings: ' . implode( ' | ', $result['warnings'] ) );
        $cli->output( '  errors: ' . implode( ' | ', $result['errors'] ) );
    }
}

// A URL that is already registered gets its url_id in a dry run too (read
// only), so a dry-run upsert compares equal to what a real run stores.
$registered = eZDB::instance()->arrayQuery( 'SELECT id, url FROM ezurl ORDER BY id', array( 'limit' => 1 ) );
if ( $registered )
{
    $result = expMcpRichTextConverter::convert( '[x](' . $registered[0]['url'] . ')', 'markdown', 'ezxmltext',
                                                array( 'dry_run' => true ) );
    if ( strpos( (string)$result['xml'], 'url_id="' . (int)$registered[0]['id'] . '"' ) === false )
    {
        $failed++;
        $cli->error( 'FAIL a registered URL got no url_id in a dry run: ' . (string)$result['xml'] );
    }
    else
    {
        $cli->output( 'ok   a registered URL keeps its url_id in a dry run' );
    }
}

if ( $urlRows() !== $urlRowsBefore )
{
    $failed++;
    $cli->error( 'FAIL a dry run changed the number of rows in ezurl.' );
}
else
{
    $cli->output( 'ok   no ezurl row written by the dry runs' );
}

$cli->output( $failed ? "$failed of " . count( $cases ) . ' case(s) failed.' : 'All ' . count( $cases ) . ' cases passed.' );
$script->shutdown( $failed ? 1 : 0 );
