{* Closing of every Setup > MCP page (opened by mcp/parts/header.tpl), and the script of the copy buttons
   (javascript/expmcp.js): a button with data-exp-mcp-copy copies the text of the element whose id it names.
   Without javascript the buttons stay hidden. *}
</div></div></div>

</div>
{* A file, not an inline <script>: the pages work under a Content-Security-Policy without 'unsafe-inline'. *}
{ezscript_require( 'expmcp.js' )}
