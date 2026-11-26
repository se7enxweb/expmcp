<?php
/**
 * File sources for exp_content_write (expMcpContentWriteTool): the
 * attribute value {"source": "<path or URL>", "alt": "...", "filename": "..."}
 * of ezimage, ezbinaryfile and ezmedia attributes, and the images of rich
 * text (html, markdown) that become image objects below
 * [RichText] ImageParentNodeID.
 *
 * Reading the source is expMcpFileSource's job (allowlists, address checks,
 * size cap, sniffed type). This part decides what is read when:
 *
 *  - every source is checked before anything is written (a dry run stops
 *    there: a local file is hashed in place, a URL is checked up to its
 *    resolved addresses, nothing is downloaded);
 *  - the file is fetched only after the permission check of the write it
 *    belongs to, into a temporary file named as it should be stored (the
 *    datatypes keep the base name of the path they are given as the
 *    original file name), and handed to the datatype's own fromString();
 *  - an existing value is compared by the sha1 of the stored original (and
 *    the alternative text and file name, when given): equal is "unchanged";
 *  - the temporary files are removed after every item.
 *
 * Images in rich text: each image source is fetched, its sha1 gives the
 * remote id "expmcp-img-<sha1>"; an object with that remote id is reused,
 * otherwise one of [RichText] ImageClass is created below
 * [RichText] ImageParentNodeID (content/create checked by the kernel), and
 * the image is embedded as ezobject://ID. An image that is refused stays a
 * link to its URL with a warning, as without the setting.
 */
trait expMcpContentWriteFiles
{
    /** @var array<string, string> datatype => target of expMcpFileSource */
    private static $fileDatatypes = array( 'ezimage' => 'image', 'ezbinaryfile' => 'file', 'ezmedia' => 'media' );

    /** @var expMcpFileSource|null */
    private $fileSourceInstance = null;

    /** @var array<string, array> attribute identifier => spec, of the current item */
    private $fileSpecs = array();

    /** @var list<array> the "files" report of the current item */
    private $fileReport = array();

    /** @var list<array> the "images" report of the current item */
    private $imagePlan = array();

    /** @var array<string, array> src => resolved image, within one item */
    private $imageCache = array();

    /** @var array|null the rich text of the current write (planValues()), converted for real after its checks */
    private $pendingRich = null;

    // ── attribute values ─────────────────────────────────────────────────────

    /**
     * Splits the {"source": ...} values off $attributes.
     *
     * @param array $types attribute identifier => datatype string
     * @return array( array the other values, array identifier => spec, array errors )
     */
    public static function splitFileValues( array $attributes, array $types, $format )
    {
        $rest   = array();
        $specs  = array();
        $errors = array();
        foreach ( $attributes as $identifier => $value )
        {
            $identifier = (string)$identifier;
            if ( !is_array( $value ) || !array_key_exists( 'source', $value ) )
            {
                $rest[$identifier] = $value;
                continue;
            }
            $type = isset( $types[$identifier] ) ? (string)$types[$identifier] : '';
            if ( !isset( self::$fileDatatypes[$type] ) )
            {
                $errors[] = array( 'attribute' => $identifier,
                                   'reason'    => 'a {"source": ...} value is only accepted for ezimage, ezbinaryfile and ezmedia '
                                                . 'attributes, this one is ' . ( $type !== '' ? $type : 'unknown' ) );
                continue;
            }
            if ( $format === 'serialized' )
            {
                $errors[] = array( 'attribute' => $identifier, 'reason' => 'a {"source": ...} value cannot be combined with format "serialized"' );
                continue;
            }
            $unknown = array_diff( array_map( 'strval', array_keys( $value ) ), array( 'source', 'alt', 'filename' ) );
            if ( $unknown !== array() )
            {
                $errors[] = array( 'attribute' => $identifier, 'reason' => 'unknown fields in the file value: ' . implode( ', ', $unknown )
                                                                         . ' (known: source, alt, filename)' );
                continue;
            }
            if ( !is_string( $value['source'] ) || trim( $value['source'] ) === '' )
            {
                $errors[] = array( 'attribute' => $identifier, 'reason' => '"source" must be a local path or an http(s) URL' );
                continue;
            }
            foreach ( array( 'alt', 'filename' ) as $key )
            {
                if ( isset( $value[$key] ) && !is_string( $value[$key] ) )
                {
                    $errors[] = array( 'attribute' => $identifier, 'reason' => "\"{$key}\" must be a string" );
                    continue 2;
                }
            }
            if ( isset( $value['alt'] ) && $type !== 'ezimage' )
            {
                $errors[] = array( 'attribute' => $identifier, 'reason' => '"alt" is only for ezimage attributes' );
                continue;
            }
            $specs[$identifier] = array(
                'source'   => trim( $value['source'] ),
                'alt'      => isset( $value['alt'] ) ? (string)$value['alt'] : null,
                'filename' => isset( $value['filename'] ) && trim( $value['filename'] ) !== '' ? trim( $value['filename'] ) : null,
                'datatype' => $type,
                'target'   => self::$fileDatatypes[$type],
            );
        }

        return array( $rest, $specs, $errors );
    }

    /**
     * Takes the file values of one write off $attributes and checks every
     * source (without a download). The specs are kept for materializeFiles().
     *
     * @return array( array the other values, array errors )
     */
    private function takeFileValues( array $attributes, array $types, $format )
    {
        list( $rest, $specs, $errors ) = self::splitFileValues( $attributes, $types, $format );
        $this->fileSpecs = array();
        foreach ( $specs as $identifier => $spec )
        {
            try
            {
                $spec['checked'] = $this->fileSource()->check( $spec['source'], $spec['target'] );
                $this->fileSpecs[$identifier] = $spec;
            }
            catch ( RuntimeException $e )
            {
                $errors[] = array( 'attribute' => $identifier, 'reason' => $e->getMessage() );
            }
        }

        return array( $rest, $errors );
    }

    private function hasFileValues()
    {
        return $this->fileSpecs !== array();
    }

    /**
     * Puts the file values into $values, in the fromString() form of their
     * datatype ("<temporary path>|<alt>" for ezimage, the path otherwise).
     * With $object (an update), a value whose stored original has the same
     * sha1 (and the same alt text and file name, where given) is left out
     * when $compare, and the stored alt text is kept when none is given. In
     * a dry run nothing is fetched: a local file is compared by its sha1, a
     * URL counts as changed (it is compared after the download).
     *
     * @return array( array values, array errors )
     */
    private function materializeFiles( array $values, $object, $language, $dryRun, $compare )
    {
        $errors = array();
        foreach ( $this->fileSpecs as $identifier => $spec )
        {
            $stored = $object !== null ? $this->storedFile( $object, (string)$language, $identifier ) : null;
            $report = array( 'attribute' => $identifier, 'source' => $spec['source'] );
            if ( $dryRun )
            {
                $checked = $spec['checked'];
                if ( $checked['kind'] === 'path' )
                {
                    $report += array( 'sha1' => $checked['sha1'], 'bytes' => $checked['bytes'], 'mime' => $checked['mime'] );
                    if ( $compare && self::sameFile( $stored, $spec, $checked['sha1'], $checked['filename'] ) )
                    {
                        $this->fileReport[] = $report + array( 'outcome' => 'unchanged' );
                        continue;
                    }
                    $this->fileReport[] = $report + array( 'outcome' => 'planned' );
                }
                else
                {
                    $this->fileReport[] = $report + array( 'outcome' => 'planned',
                                                           'note'    => 'not downloaded in a dry run; compared with the stored file after the download' );
                }
                // Never written: a dry run only compares.
                $values[$identifier] = 'expmcp-file-source:' . $spec['source'];
                continue;
            }

            try
            {
                $fetched = $this->fileSource()->fetch( $spec['source'], $spec['target'], $spec['filename'] );
            }
            catch ( RuntimeException $e )
            {
                $errors[] = array( 'attribute' => $identifier, 'reason' => $e->getMessage() );
                continue;
            }
            $report += array( 'sha1' => $fetched['sha1'], 'bytes' => $fetched['bytes'], 'mime' => $fetched['mime'], 'filename' => $fetched['filename'] );
            if ( $compare && self::sameFile( $stored, $spec, $fetched['sha1'], $fetched['filename'] ) )
            {
                $this->fileReport[] = $report + array( 'outcome' => 'unchanged' );
                continue;
            }
            $alt = $spec['alt'];
            if ( $alt === null && $stored !== null && isset( $stored['alt'] ) )
            {
                $alt = (string)$stored['alt'];
            }
            $values[$identifier] = self::fileValueString( $spec['datatype'], $fetched['path'], $alt );
            $this->fileReport[]  = $report + array( 'outcome' => 'changed' );
        }

        return array( $values, $errors );
    }

    /**
     * The fromString() form of a file value.
     */
    public static function fileValueString( $datatype, $path, $alt )
    {
        return $datatype === 'ezimage' ? $path . '|' . (string)$alt : (string)$path;
    }

    /**
     * Whether the stored file equals the source: the same sha1, and the same
     * alt text and file name where the value gives them.
     *
     * @param array|null $stored storedFile()
     */
    public static function sameFile( $stored, array $spec, $sha1, $filename )
    {
        if ( !is_array( $stored ) || !isset( $stored['sha1'] ) || $stored['sha1'] !== $sha1 )
        {
            return false;
        }
        if ( $spec['alt'] !== null && (string)( $stored['alt'] ?? '' ) !== $spec['alt'] )
        {
            return false;
        }
        if ( $spec['filename'] !== null && (string)( $stored['filename'] ?? '' ) !== (string)$filename )
        {
            return false;
        }

        return true;
    }

    /**
     * Removes the temporary files and forgets the item's file values.
     */
    private function releaseFiles()
    {
        if ( $this->fileSourceInstance !== null )
        {
            $this->fileSourceInstance->release();
        }
        $this->fileSpecs   = array();
        $this->imageCache  = array();
        $this->pendingRich = null;
    }

    /**
     * $answer with the "files" and "images" reports of the write, which are
     * then reset.
     */
    private function withFileReports( $answer )
    {
        if ( is_array( $answer ) )
        {
            if ( $this->fileReport !== array() )
            {
                $answer['files'] = $this->fileReport;
            }
            if ( $this->imagePlan !== array() )
            {
                $answer['images'] = $this->imagePlan;
            }
        }
        $this->fileReport = array();
        $this->imagePlan  = array();

        return $answer;
    }

    // ── rich text: plan first, convert for real after the checks ─────────────

    /**
     * Prepares the values of a write in plan mode: rich text is converted
     * without registering link URLs in ezurl and with images only checked
     * (no download, no image object). What the checks of the write need,
     * and what a dry run reports. realizeRichValues() converts for real.
     *
     * @return array( values, errors, warnings ) as prepareValues()
     */
    private function planValues( array $attributes, $format, array $types, $dryRun )
    {
        $this->pendingRich = array( 'attributes' => $attributes, 'format' => (string)$format, 'types' => $types, 'dry_run' => (bool)$dryRun );

        return self::prepareValues( $attributes, $format, $types, $this->richTextConverter(), true, $this->imageResolver( true ) );
    }

    /**
     * Converts the rich text of the write planned by planValues() for real
     * -- link URLs registered, images fetched and created or reused -- and
     * puts the results over $values. Called only after the write's
     * permission and existence checks; nothing in a dry run. The plan's
     * conversion warnings and image report of those attributes are replaced.
     *
     * @param list<string>|null $only the attributes to convert (null: every rich text attribute)
     * @return array( values, errors, warnings )
     */
    private function realizeRichValues( array $values, array $warnings, ?array $only = null )
    {
        $pending   = $this->pendingRich;
        $converter = $this->richTextConverter();
        if ( $pending === null || $pending['dry_run'] || $converter === null || !in_array( $pending['format'], self::RICH_FORMATS, true ) )
        {
            return array( $values, array(), $warnings );
        }
        $rich = array();
        foreach ( $pending['attributes'] as $identifier => $value )
        {
            $type = isset( $pending['types'][$identifier] ) ? (string)$pending['types'][$identifier] : '';
            if ( $type !== '' && $converter::supportsDatatype( $type ) && ( $only === null || in_array( (string)$identifier, $only, true ) ) )
            {
                $rich[(string)$identifier] = $value;
            }
        }
        if ( $rich === array() )
        {
            return array( $values, array(), $warnings );
        }

        $planned          = $this->imagePlan;
        $this->imagePlan  = array();
        $this->imageCache = array();
        list( $real, $errors, $realWarnings ) = self::prepareValues( $rich, $pending['format'], $pending['types'], $converter, false,
                                                                     $this->imageResolver( false ) );
        $resolved = array_column( $this->imagePlan, 'src' );
        foreach ( $planned as $entry )
        {
            if ( !in_array( $entry['src'], $resolved, true ) )
            {
                $this->imagePlan[] = $entry;
            }
        }
        $kept = array();
        foreach ( $warnings as $warning )
        {
            if ( !( isset( $warning['code'], $warning['attribute'] ) && $warning['code'] === 'conversion' && isset( $rich[$warning['attribute']] ) ) )
            {
                $kept[] = $warning;
            }
        }

        return array( $real + $values, $errors, array_merge( $kept, $realWarnings ) );
    }

    // ── images in rich text ──────────────────────────────────────────────────

    /**
     * The "images" callback of the rich text converter, or null when
     * [RichText] ImageParentNodeID is not set (images then become links).
     *
     * @param bool $planOnly check the sources, create nothing (dry run, skipped item)
     */
    private function imageResolver( $planOnly )
    {
        $parentNodeId = (int)$this->setting( 'RichText', 'ImageParentNodeID', 0 );
        if ( $parentNodeId < 1 )
        {
            return null;
        }

        return function ( array $images ) use ( $planOnly, $parentNodeId )
        {
            $map      = array();
            $warnings = array();
            foreach ( $images as $image )
            {
                $src = (string)$image['src'];
                if ( !isset( $this->imageCache[$src] ) )
                {
                    $this->imageCache[$src] = $this->resolveImage( $image, $parentNodeId, $planOnly );
                    $this->imagePlan[]      = array( 'src' => $src ) + array_diff_key( $this->imageCache[$src], array( 'embed' => true ) );
                }
                $resolved = $this->imageCache[$src];
                if ( isset( $resolved['embed'] ) )
                {
                    $map[$src] = $resolved['embed'];
                }
                elseif ( $resolved['action'] === 'refused' )
                {
                    $warnings[] = "Image '{$src}' not embedded ({$resolved['reason']}); it became a link to its URL.";
                }
                else
                {
                    $warnings[] = "Image '{$src}' would become an image object on a real run ({$resolved['action']}).";
                }
            }

            return array( 'map' => $map, 'warnings' => $warnings );
        };
    }

    /**
     * One image source: reused, created, or refused (with the reason).
     *
     * @return array 'action' => create|reuse|refused|'create (or reuse after download)', 'reason', 'object_id', 'embed'
     */
    private function resolveImage( array $image, $parentNodeId, $planOnly )
    {
        $src = (string)$image['src'];
        // An HTML src is a URL: a local path arrives percent-encoded.
        $source = expMcpFileSource::kind( $src ) === 'path' ? rawurldecode( $src ) : $src;
        try
        {
            list( $parentNode, $class, $imageAttribute, $nameAttribute ) = $this->imageTarget( $parentNodeId );
            // content/create of the image class below the image node, also
            // in a dry run (the check reads only).
            $this->guardian->assertCanCreate( $parentNode, $class, $this->defaultLanguage() );
            if ( $planOnly )
            {
                $checked = $this->fileSource()->check( $source, 'image' );
                if ( $checked['kind'] !== 'path' )
                {
                    return array( 'action' => 'create (or reuse after download)' );
                }
                $existing = $this->reusableImage( self::imageRemoteId( $checked['sha1'] ), $class );

                return $existing !== null
                    ? array( 'action' => 'reuse', 'object_id' => $existing, 'embed' => 'ezobject://' . $existing )
                    : array( 'action' => 'create' );
            }

            $fetched  = $this->fileSource()->fetch( $source, 'image' );
            $remoteId = self::imageRemoteId( $fetched['sha1'] );
            $existing = $this->reusableImage( $remoteId, $class );
            if ( $existing !== null )
            {
                return array( 'action' => 'reuse', 'object_id' => $existing, 'embed' => 'ezobject://' . $existing );
            }

            $alt    = trim( (string)$image['alt'] );
            $values = array( $imageAttribute => self::fileValueString( 'ezimage', $fetched['path'], $alt ) );
            if ( $nameAttribute !== null )
            {
                $values[$nameAttribute] = $alt !== '' ? $alt : (string)pathinfo( $fetched['filename'], PATHINFO_FILENAME );
            }
            $result = $this->createThroughKernel( $parentNode, $class, $values, 'string', null, $remoteId );
            if ( !empty( $result['rejected'] ) )
            {
                $reasons = array();
                foreach ( $result['rejected'] as $rejected )
                {
                    $reasons[] = $rejected['attribute'] . ': ' . $rejected['reason'];
                }

                return array( 'action' => 'refused', 'reason' => 'the image object was not created (' . implode( '; ', $reasons ) . ')' );
            }
            $objectId = (int)$result['object_id'];
            $this->guardian->audit( 'content.create', array(
                'object_id' => $objectId,
                'class'     => (string)$class->attribute( 'identifier' ),
                'parent'    => (int)$parentNodeId,
                'via'       => 'rich_text_image',
            ) );
            $this->guardian->invalidate( array( $objectId ) );

            return array( 'action' => 'create', 'object_id' => $objectId, 'embed' => 'ezobject://' . $objectId );
        }
        catch ( RuntimeException $e )
        {
            return array( 'action' => 'refused', 'reason' => $e->getMessage() );
        }
    }

    /**
     * Where image objects go and what they are made of.
     *
     * @return array( eZContentObjectTreeNode, eZContentClass, image attribute, name attribute or null )
     * @throws RuntimeException when the node or the class does not fit
     */
    private function imageTarget( $parentNodeId )
    {
        $parentNode = eZContentObjectTreeNode::fetch( (int)$parentNodeId );
        if ( !$parentNode instanceof eZContentObjectTreeNode )
        {
            throw new RuntimeException( "[RichText] ImageParentNodeID {$parentNodeId} is no node" );
        }
        $identifier = (string)$this->setting( 'RichText', 'ImageClass', 'image' );
        $class      = $this->contentClass( $identifier );
        if ( !$class instanceof eZContentClass )
        {
            throw new RuntimeException( "[RichText] ImageClass '{$identifier}' is no content class" );
        }
        $types = $this->classAttributeTypes( $class );
        $image = array_search( 'ezimage', $types, true );
        if ( $image === false )
        {
            throw new RuntimeException( "[RichText] ImageClass '{$identifier}' has no ezimage attribute" );
        }
        $name = isset( $types['name'] ) && $types['name'] === 'ezstring' ? 'name' : array_search( 'ezstring', $types, true );

        return array( $parentNode, $class, (string)$image, $name === false ? null : (string)$name );
    }

    /**
     * The remote id of the image object made from a file with this sha1.
     */
    public static function imageRemoteId( $sha1 )
    {
        return 'expmcp-img-' . strtolower( (string)$sha1 );
    }

    /**
     * The id of the published object with this remote id, or null when there
     * is none. Only an object of the image class that the write account may
     * read is embedded; any other object with that remote id is a refusal (a
     * second object cannot take the same remote id).
     *
     * @throws RuntimeException when one exists but is not published (draft,
     *         trash), is of another class, or may not be read
     */
    private function reusableImage( $remoteId, eZContentClass $class )
    {
        $object = $this->objectByRemoteId( $remoteId );
        if ( !$object instanceof eZContentObject )
        {
            return null;
        }
        if ( (int)$object->attribute( 'status' ) !== self::OBJECT_PUBLISHED )
        {
            throw new RuntimeException( "an object with remote id '{$remoteId}' exists but is not published (a draft, or in the trash)" );
        }
        $actual   = (string)$object->attribute( 'class_identifier' );
        $expected = (string)$class->attribute( 'identifier' );
        if ( $actual !== $expected )
        {
            throw new RuntimeException( "the object with remote id '{$remoteId}' is of class '{$actual}', not the image class '{$expected}'" );
        }
        $this->guardian->assertCan( $object, 'read' );

        return (int)$object->attribute( 'id' );
    }

    // ── kernel access (overridden in the unit tests) ─────────────────────────

    /**
     * The reader of this tool instance, made once (releaseFiles() empties it).
     *
     * @return expMcpFileSource
     */
    private function fileSource()
    {
        if ( $this->fileSourceInstance === null )
        {
            $this->fileSourceInstance = $this->createFileSource();
        }

        return $this->fileSourceInstance;
    }

    /**
     * @return expMcpFileSource
     */
    protected function createFileSource()
    {
        return expMcpFileSource::fromIni( $this->ini, $this->fileTmpDir(), eZSys::rootDir() );
    }

    /**
     * Temporary files go to the VarDir cache of the siteaccess.
     */
    protected function fileTmpDir()
    {
        return rtrim( eZSys::cacheDirectory(), '/' ) . '/expmcp/file-import';
    }

    /**
     * What is stored in a file attribute in $language: the sha1 of the
     * original file, the alternative text (ezimage) and the original file
     * name; null when the attribute holds no file.
     *
     * @return array|null 'sha1', 'alt', 'filename'
     */
    protected function storedFile( eZContentObject $object, $language, $identifier )
    {
        if ( !in_array( (string)$language, (array)$object->availableLanguages(), true ) )
        {
            return null;
        }
        $dataMap   = $object->fetchDataMap( false, (string)$language );
        $attribute = isset( $dataMap[$identifier] ) ? $dataMap[$identifier] : null;
        if ( !$attribute instanceof eZContentObjectAttribute || !$attribute->hasContent() )
        {
            return null;
        }
        $content = $attribute->content();
        if ( $attribute->attribute( 'data_type_string' ) === 'ezimage' )
        {
            $original = is_object( $content ) ? $content->attribute( 'original' ) : null;
            if ( !is_array( $original ) || empty( $original['url'] ) )
            {
                return null;
            }
            $path     = (string)$original['url'];
            $alt      = (string)$content->attribute( 'alternative_text' );
            $filename = isset( $original['original_filename'] ) ? (string)$original['original_filename'] : '';
        }
        else
        {
            if ( !is_object( $content ) )
            {
                return null;
            }
            $path     = (string)$content->attribute( 'filepath' );
            $alt      = null;
            $filename = (string)$content->attribute( 'original_filename' );
        }

        if ( is_file( $path ) )
        {
            $sha1 = sha1_file( $path );
        }
        else
        {
            // A cluster setup keeps the file in its backend.
            $handler  = eZClusterFileHandler::instance( $path );
            $contents = $handler->exists() ? $handler->fetchContents() : false;
            $sha1     = is_string( $contents ) ? sha1( $contents ) : false;
        }

        return array( 'sha1' => is_string( $sha1 ) ? $sha1 : null, 'alt' => $alt, 'filename' => $filename );
    }
}
