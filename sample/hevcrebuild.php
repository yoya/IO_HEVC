<?php

if (is_readable('vendor/autoload.php')) {
    require 'vendor/autoload.php';
} else {
    require_once 'IO/HEVC.php';
}

$options = getopt("f:");

function usage() {
    fprintf(STDERR, "Usage: php hevcrebuild.php -f <hevc_file>\n");
    fprintf(STDERR, "ex) php hevcrebuild.php -f test.265 > out.265\n");
}

if (isset($options['f']) === false) {
    usage();
    exit(1);
}
$filename = $options['f'];

if ($filename === "-") {
    $filename = "php://stdin";
} else if (is_readable($filename) === false) {
    usage();
    exit(1);
}

$hevcdata = file_get_contents($filename);

$hevc = new IO_HEVC();
try {
    $hevc->parse($hevcdata);
    $out = $hevc->build();
} catch (Exception $e) {
    fprintf(STDERR, "%s\n", $e->getMessage());
    exit(1);
}
echo $out;
