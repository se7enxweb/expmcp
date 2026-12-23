<?php
/**
 * @package expmcp
 * @class   expmcpInfo
 **/

class expmcpInfo
{
    public static function info()
    {
        return array(
            'Name'      => 'expmcp: MCP server for Exponential',
            'Version'   => "8.2.2",
            'Official status'   => "Supported",
            'Copyright' => "Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.",
            'License'   => "GNU General Public License v2.0 (or any later version)",
            'Info_url'  => 'https://github.com/se7enxweb/expmcp',
            'Includes the following third-party software' => array(
                'Name'      => 'mcp/sdk (the official PHP SDK of the Model Context Protocol)',
                'Version'   => '0.10.0',
                'Copyright' => 'Copyright (c) the Model Context Protocol PHP SDK contributors (Christopher Hertel, Kyrian Obikwelu, Tobias Nyholm and others)',
                'License'   => 'Apache License 2.0 (parts MIT License)',
                'Info_url'  => 'https://github.com/modelcontextprotocol/php-sdk',
            ),
            'Includes the following third-party software (2)' => array(
                'Name'      => 'Opis JSON Schema (with opis/string, opis/uri)',
                'Version'   => 'json-schema 2.6.3, string 2.2.0, uri 1.2.0',
                'Copyright' => 'Copyright (c) Zindex Software',
                'License'   => 'Apache License 2.0',
                'Info_url'  => 'https://opis.io/json-schema',
            ),
            'Includes the following third-party software (3)' => array(
                'Name'      => 'phpDocumentor ReflectionDocBlock, TypeResolver, ReflectionCommon',
                'Version'   => 'ReflectionDocBlock 6.0.3, TypeResolver 2.1.0, ReflectionCommon 2.2.1',
                'Copyright' => 'Copyright (c) 2010 Mike van Riel',
                'License'   => 'MIT License',
                'Info_url'  => 'https://www.phpdoc.org/',
            ),
            'Includes the following third-party software (4)' => array(
                'Name'      => 'Symfony Uid (with symfony/polyfill-uuid)',
                'Version'   => 'uid 8.2.0',
                'Copyright' => 'Copyright (c) 2020-present Fabien Potencier',
                'License'   => 'MIT License',
                'Info_url'  => 'https://symfony.com/components/Uid',
            ),
            'Includes the following third-party software (5)' => array(
                'Name'      => 'PHP-HTTP Discovery',
                'Version'   => '1.21.0',
                'Copyright' => 'Copyright (c) 2015-2016 PHP HTTP Team',
                'License'   => 'MIT License',
                'Info_url'  => 'https://php-http.org/',
            ),
        );
    }
}
