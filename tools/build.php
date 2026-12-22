<?php
$root = dirname(__DIR__);
$output = "<?php\n";

foreach (['Configuration.php', 'GitDiagnostics.php', 'GitDeployer.php', 'WebApplication.php', 'Application.php', 'main.php'] as $module) {
    $source = file_get_contents($root . '/src/' . $module);

    if ($source === false || substr($source, 0, 6) !== "<?php\n") {
        fwrite(STDERR, "Cannot build module: " . $module . "\n");
        exit(1);
    }

    $output .= substr($source, 6) . "\n";
}

$directory = $root . '/dist';

if (!is_dir($directory) && !mkdir($directory) && !is_dir($directory)) {
    exit(1);
}

$temporary = tempnam($directory, '.build-');

if ($temporary === false) {
    exit(1);
}

try {
    if (realpath(dirname($temporary)) !== realpath($directory)) {
        throw new RuntimeException('Temporary file must be in the output directory.');
    }

    if (file_put_contents($temporary, $output) !== strlen($output)) {
        throw new RuntimeException('Cannot write the complete artifact.');
    }

    $lint = proc_open([PHP_BINARY, '-n', '-l', $temporary], [1 => STDERR, 2 => STDERR], $pipes);

    if (!is_resource($lint) || proc_close($lint) !== 0) {
        throw new RuntimeException('Artifact failed syntax validation.');
    }

    if (!rename($temporary, $directory . '/oc.deployer.php')) {
        throw new RuntimeException('Cannot publish the built artifact.');
    }
} finally {
    if (file_exists($temporary)) {
        unlink($temporary);
    }
}
