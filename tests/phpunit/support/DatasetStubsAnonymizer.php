<?php
/**
 * Test support for the dataset anonymizer, its handlers, the placeholder
 * files and the leak scanner. All of it is kernel-free, so
 * there is nothing of the kernel to fake: this file loads the classes
 * (autoloads are generated later) and provides a recording report and three
 * project-handler fakes for the registration tests.
 */

declare(strict_types=1);

if ( !function_exists( 'expMcpDatasetAnonLoad' ) )
{
    /**
     * Load the anonymizer classes in dependency order.
     */
    function expMcpDatasetAnonLoad(): void
    {
        $dir = dirname( __DIR__, 3 ) . '/classes/dataset';
        foreach ( array(
            'expmcpdatasetvalue.php',
            'expmcpdatasethandler.php',
            'expmcpdatasetwords.php',
            'expmcpdatasetpdf.php',
            'expmcpdatasetfilefactory.php',
            'expmcpdatasetcontext.php',
            'expmcpdatasetpackageshim.php',
            'expmcpdatasetleakscanner.php',
            'handlers/expmcpdatasethandlerbase.php',
        ) as $file )
        {
            require_once $dir . '/' . $file;
        }
        foreach ( glob( $dir . '/handlers/*.php' ) ?: array() as $file )
        {
            require_once $file;
        }
        require_once $dir . '/expmcpdatasetanonymizer.php';
    }
}

expMcpDatasetAnonLoad();

if ( !class_exists( 'ExpMcpDatasetAnonRecordingReport', false ) )
{
    /**
     * Records what the context and the scanner forward (the methods of
     * expMcpDatasetReport they call).
     */
    final class ExpMcpDatasetAnonRecordingReport
    {
        /** @var array<int, array<int, mixed>> */
        public array $calls = array();

        public function warn( $code, $message, array $context = array() ): void
        {
            $this->calls[] = array( 'warn', $code, $message, $context );
        }

        public function clearTextAttribute( $classIdentifier, $attributeIdentifier, $reason ): void
        {
            $this->calls[] = array( 'clearTextAttribute', $classIdentifier, $attributeIdentifier, $reason );
        }

        public function cutRelation( $fromObjectId, $toObjectId, $reason ): void
        {
            $this->calls[] = array( 'cutRelation', $fromObjectId, $toObjectId, $reason );
        }

        public function leakFinding( $location, $kind, $masked ): void
        {
            $this->calls[] = array( 'leakFinding', $location, $kind, $masked );
        }
    }
}

if ( !class_exists( 'ExpMcpDatasetAnonThrowingHandler', false ) )
{
    /** A project handler that fails. */
    final class ExpMcpDatasetAnonThrowingHandler implements expMcpDatasetHandler
    {
        public function datatypes()
        {
            return array();
        }

        public function anonymize( expMcpDatasetValue $value, expMcpDatasetContext $context )
        {
            throw new RuntimeException( 'handler failure' );
        }
    }
}

if ( !class_exists( 'ExpMcpDatasetAnonConstantHandler', false ) )
{
    /** A working project handler. */
    final class ExpMcpDatasetAnonConstantHandler implements expMcpDatasetHandler
    {
        public function datatypes()
        {
            return array( 'myproject' );
        }

        public function anonymize( expMcpDatasetValue $value, expMcpDatasetContext $context )
        {
            return $value->withString( 'PROJECT' );
        }
    }
}

if ( !class_exists( 'ExpMcpDatasetAnonNotAHandler', false ) )
{
    /** A class that does not implement the interface. */
    final class ExpMcpDatasetAnonNotAHandler
    {
    }
}
