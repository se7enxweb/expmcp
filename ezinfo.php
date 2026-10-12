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
            'Version'   => "0.3.2",
            'Copyright' => "Copyright (C) 2026 the expmcp contributors. All rights reserved.",
            'License'   => "GNU General Public License v2.0 (or any later version)",
            'Info_url'  => 'https://github.com/ekked/expmcp',
            'Includes the following third-party software' => array(
                'Name'      => 'php-mcp/server',
                'Version'   => '3.3.0',
                'Copyright' => 'Copyright (c) 2025 Kyrian Obikwelu',
                'License'   => 'MIT License',
                'Info_url'  => 'https://github.com/php-mcp/server',
            ),
            'Includes the following third-party software (2)' => array(
                'Name'      => 'php-mcp/schema',
                'Version'   => '1.0.2',
                'Copyright' => 'Copyright (c) 2025 Kyrian Obikwelu',
                'License'   => 'MIT License',
                'Info_url'  => 'https://github.com/php-mcp/schema',
            ),
            'Includes the following third-party software (3)' => array(
                'Name'      => 'ReactPHP (event-loop, http, socket, stream, promise, dns, cache)',
                'Version'   => 'event-loop 1.6.0, http 1.11.1, socket 1.17.0, stream 1.4.0, promise 3.3.0, dns 1.14.0, cache 1.2.0',
                'Copyright' => 'Copyright (c) 2012 Christian Lück, Cees-Jan Kiewiet, Jan Sorgalla, Chris Boden, Igor Wiedler',
                'License'   => 'MIT License',
                'Info_url'  => 'https://reactphp.org/',
            ),
            'Includes the following third-party software (4)' => array(
                'Name'      => 'Opis JSON Schema (with opis/string, opis/uri)',
                'Version'   => '2.6.0',
                'Copyright' => 'Copyright (c) Zindex Software',
                'License'   => 'Apache License 2.0',
                'Info_url'  => 'https://opis.io/json-schema',
            ),
            'Includes the following third-party software (5)' => array(
                'Name'      => 'phpDocumentor ReflectionDocBlock, TypeResolver, ReflectionCommon',
                'Version'   => '5.6.7',
                'Copyright' => 'Copyright (c) 2010 Mike van Riel',
                'License'   => 'MIT License',
                'Info_url'  => 'https://www.phpdoc.org/',
            ),
            'Includes the following third-party software (6)' => array(
                'Name'      => 'Symfony Finder',
                'Version'   => '7.4.20',
                'Copyright' => 'Copyright (c) 2004-present Fabien Potencier',
                'License'   => 'MIT License',
                'Info_url'  => 'https://symfony.com/components/Finder',
            ),
            'Includes the following third-party software (7)' => array(
                'Name'      => 'Evenement',
                'Version'   => '3.0.2',
                'Copyright' => 'Copyright (c) 2011 Igor Wiedler',
                'License'   => 'MIT License',
                'Info_url'  => 'https://github.com/igorw/evenement',
            ),
        );
    }
}
