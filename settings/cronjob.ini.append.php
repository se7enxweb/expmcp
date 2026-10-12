<?php /* #?ini charset="utf-8"?

# Housekeeping for expmcp, in a part of its own so it runs only when asked for:
#   php runcronjobs.php -s <siteaccess where expmcp is active> mcp
# Hourly is enough (see doc/cronjobs.md). Nothing is added to the default part.
[CronjobSettings]
ExtensionDirectories[]=expmcp

[CronjobPart-mcp]
Scripts[]=mcp_log_rotate.php
Scripts[]=mcp_prune.php
Scripts[]=mcp_selftest.php

*/ ?>
