<?php

declare(strict_types=1);

// Stands in for a PHP binary that fails before the built-in server listens.
fwrite(STDERR, "a detail from the failed start\n");

exit(3);
