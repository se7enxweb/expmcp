<?php
/**
 * One attribute value on its way through the anonymizer.
 *
 * The value is a plain data object: it never holds a kernel object, so every
 * handler can be tested without a database. The serializer builds it from a
 * live eZContentObjectAttribute, the anonymizer passes it through exactly one
 * handler, and the serializer writes what comes back.
 *
 * **What it carries.**
 *
 *   - `datatype`    the data type string (`ezstring`, `ezxmltext`, ...).
 *   - `serialized`  the `<ezobject:attribute>` element as an XML string, in
 *                   the form eZDataType::serializeContentObjectAttribute()
 *                   produces (for ezxmltext: links carry `href`, internal
 *                   targets `object_remote_id`/`node_remote_id`). Null when
 *                   the serializer could not produce one.
 *   - `string`      the toString() value, null when not exported.
 *   - `identity`    where the value belongs: `class` (class identifier),
 *                   `attribute` (attribute identifier), `object_id`,
 *                   `language` (locale), `node_ids` (the object's node ids,
 *                   used by `Keep[...]=node:` and `seeds-only`), `version`.
 *   - `files`       the files the datatype appended to the package, keyed by
 *                   the file key it used. Before anonymizing an entry holds
 *                   what the source knows (`source` path as recorded by the
 *                   package shim, `mime_type`, `filename`,
 *                   `original_filename`, `filesize`, for images `width` and
 *                   `height`, for PDFs optionally `pages`). After anonymizing
 *                   a replaced entry holds the generated placeholder
 *                   (`path` absolute staging path, `package_path`
 *                   `files/<sha1>.<ext>`, `sha1`, `size`, `mime_type`,
 *                   `extension`, `name` = `file-<n>.<ext>`) and NO `source`.
 *                   An entry that still has `source` after anonymizing was
 *                   kept on purpose (Keep[] positive list); only then may the
 *                   package writer copy the original.
 *   - `meta`        free datatype facts the serializer adds (image `width`,
 *                   `height`, `mime_type`; PDF `pages`).
 *   - `notes`       what the handler wants reported, each
 *                   `array( 'level' => 'info'|'warning'|'error', 'code' => ..., 'message' => ... )`.
 *                   Messages never contain the value itself.
 *   - `dropped`     the value must not be exported at all (ezuser, ...).
 *   - `clear_text`  the value left the anonymizer unchanged; the reason is
 *                   recorded in the report.
 *
 * **Immutable.** Every `with*()` returns a changed copy, so a handler can
 * never modify the value the caller still holds.
 */
final class expMcpDatasetValue
{
    /** @var string */
    private $datatype;

    /** @var string|null */
    private $serialized;

    /** @var string|null */
    private $string;

    /** @var array */
    private $identity;

    /** @var array */
    private $files;

    /** @var array */
    private $meta;

    /** @var array */
    private $notes = array();

    /** @var string|null Reason when dropped. */
    private $dropped = null;

    /** @var string|null Reason when kept in clear text. */
    private $clearText = null;

    /**
     * @param string      $datatype   e.g. "ezstring"
     * @param string|null $serialized the <ezobject:attribute> element as XML
     * @param string|null $string     the toString() value
     * @param array       $identity   class, attribute, object_id, language, node_ids, version
     * @param array       $files      file key => file info, see class comment
     * @param array       $meta       datatype facts (width, height, pages, ...)
     */
    public function __construct( $datatype, $serialized = null, $string = null, array $identity = array(), array $files = array(), array $meta = array() )
    {
        $this->datatype   = (string)$datatype;
        $this->serialized = $serialized === null ? null : (string)$serialized;
        $this->string     = $string === null ? null : (string)$string;
        $this->identity   = $identity + array(
            'class'     => '',
            'attribute' => '',
            'object_id' => 0,
            'language'  => '',
            'node_ids'  => array(),
            'version'   => 0,
        );
        $this->identity['object_id'] = (int)$this->identity['object_id'];
        $this->identity['node_ids']  = array_values( array_map( 'intval', (array)$this->identity['node_ids'] ) );
        $this->files = $files;
        $this->meta  = $meta;
    }

    /** @return string */
    public function datatype()
    {
        return $this->datatype;
    }

    /** @return string|null */
    public function serialized()
    {
        return $this->serialized;
    }

    /** @return string|null */
    public function string()
    {
        return $this->string;
    }

    /** @return array */
    public function identity()
    {
        return $this->identity;
    }

    /** @return string */
    public function classIdentifier()
    {
        return (string)$this->identity['class'];
    }

    /** @return string */
    public function attributeIdentifier()
    {
        return (string)$this->identity['attribute'];
    }

    /** @return int */
    public function objectId()
    {
        return $this->identity['object_id'];
    }

    /** @return string */
    public function language()
    {
        return (string)$this->identity['language'];
    }

    /** @return int[] */
    public function nodeIds()
    {
        return $this->identity['node_ids'];
    }

    /** @return array */
    public function files()
    {
        return $this->files;
    }

    /** @return array */
    public function meta()
    {
        return $this->meta;
    }

    /**
     * @param string $name
     * @param mixed  $default
     * @return mixed
     */
    public function metaValue( $name, $default = null )
    {
        return array_key_exists( $name, $this->meta ) ? $this->meta[$name] : $default;
    }

    /** @return array[] */
    public function notes()
    {
        return $this->notes;
    }

    /** @return bool */
    public function isDropped()
    {
        return $this->dropped !== null;
    }

    /** @return string|null */
    public function dropReason()
    {
        return $this->dropped;
    }

    /** @return bool */
    public function isClearText()
    {
        return $this->clearText !== null;
    }

    /** @return string|null */
    public function clearTextReason()
    {
        return $this->clearText;
    }

    /**
     * The key every deterministic choice for this value derives from
     * (expMcpDatasetContext::words()): "<class>/<attribute>/<object>/<lang>".
     *
     * @return string
     */
    public function randomKey()
    {
        return $this->classIdentifier() . '/' . $this->attributeIdentifier() . '/' . $this->objectId() . '/' . $this->language();
    }

    /**
     * Where the value lands in the package, the form the leak scanner and
     * the report use: "objects/<id>.json#attributes.<identifier>".
     *
     * @return string
     */
    public function location()
    {
        return 'objects/' . $this->objectId() . '.json#attributes.' . $this->attributeIdentifier();
    }

    /**
     * @param string|null $serialized
     * @return expMcpDatasetValue
     */
    public function withSerialized( $serialized )
    {
        $copy = clone $this;
        $copy->serialized = $serialized === null ? null : (string)$serialized;

        return $copy;
    }

    /**
     * @param string|null $string
     * @return expMcpDatasetValue
     */
    public function withString( $string )
    {
        $copy = clone $this;
        $copy->string = $string === null ? null : (string)$string;

        return $copy;
    }

    /**
     * @param array $files file key => file info
     * @return expMcpDatasetValue
     */
    public function withFiles( array $files )
    {
        $copy = clone $this;
        $copy->files = $files;

        return $copy;
    }

    /**
     * @param array $meta merged over the existing meta
     * @return expMcpDatasetValue
     */
    public function withMeta( array $meta )
    {
        $copy = clone $this;
        $copy->meta = $meta + $this->meta;

        return $copy;
    }

    /**
     * @param string $level   info, warning or error
     * @param string $code    short machine-readable code (orphan-relation, unknown-datatype, ...)
     * @param string $message fixed wording; never the value
     * @return expMcpDatasetValue
     */
    public function withNote( $level, $code, $message )
    {
        $copy = clone $this;
        $copy->notes[] = array( 'level' => (string)$level, 'code' => (string)$code, 'message' => (string)$message );

        return $copy;
    }

    /**
     * Not exported at all.
     *
     * @param string $reason
     * @return expMcpDatasetValue
     */
    public function withDropped( $reason )
    {
        $copy = clone $this;
        $copy->dropped    = (string)$reason;
        $copy->serialized = null;
        $copy->string     = null;
        $copy->files      = array();

        return $copy;
    }

    /**
     * Exported unchanged; the report lists class/attribute with the reason.
     *
     * @param string $reason
     * @return expMcpDatasetValue
     */
    public function withClearText( $reason )
    {
        $copy = clone $this;
        $copy->clearText = (string)$reason;

        return $copy;
    }
}
