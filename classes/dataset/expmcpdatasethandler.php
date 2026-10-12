<?php
/**
 * A per-datatype anonymization handler.
 *
 * The anonymizer (expMcpDatasetAnonymizer) picks exactly one handler per
 * value by its datatype string. The built-in handlers live in
 * classes/dataset/handlers/; a project registers its own with
 * `[Anonymize] DatatypeHandler[<datatype>]=<Class>` in the rule file. The class must be loadable
 * by the autoloader, have a constructor without required arguments and
 * implement this interface; otherwise the value is emptied and reported, the
 * run does not abort.
 *
 * **Contract.**
 *
 *   1. Kernel-free. A handler sees an expMcpDatasetValue (the serialized
 *      `<ezobject:attribute>` XML string, the toString() value, file infos)
 *      and the run's expMcpDatasetContext. It never fetches objects, never
 *      reads the database and never reads INI files; everything it needs
 *      from the rule file comes through the context.
 *   2. Deterministic. Every random choice comes from
 *      `$context->words( $value->randomKey() . ... )` or a context sequence.
 *      Same seed and same input give the same bytes.
 *   3. Default-deny. Whatever the handler does not understand it replaces
 *      or empties; it never passes unknown content through.
 *   4. Form-preserving. The returned `serialized` must still be accepted by
 *      the datatype's unserializeContentObjectAttribute() on import (same
 *      element names, same attributes where the kernel reads them).
 *   5. Silent about values. Notes (`withNote()`) use fixed wording and never
 *      quote the value they are about.
 *
 * A handler returns the changed value; it may also mark it dropped
 * (`withDropped()`) or clear text (`withClearText()`). The anonymizer applies
 * the `Keep[]` positive list BEFORE asking the handler, so a handler only
 * sees values that must be anonymized - except structural handlers (see
 * expMcpDatasetAnonymizer::STRUCTURAL), which also run for kept values.
 */
interface expMcpDatasetHandler
{
    /**
     * The datatype strings this handler serves by default.
     *
     * @return string[] e.g. array( 'ezstring', 'eztext' )
     */
    public function datatypes();

    /**
     * @param expMcpDatasetValue   $value
     * @param expMcpDatasetContext $context
     * @return expMcpDatasetValue the anonymized value
     */
    public function anonymize( expMcpDatasetValue $value, expMcpDatasetContext $context );
}
