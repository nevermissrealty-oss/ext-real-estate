<?php

declare(strict_types=1);

// Run with PHP 8.4, ext-zip and ext-gd. Paths inside the ZIP are Espo extension paths.
$root = __DIR__;
$stock = dirname($root);
$pins = json_decode(file_get_contents("$root/versions.json"), true, flags: JSON_THROW_ON_ERROR);

foreach (['core' => dirname($stock) . '/espocrm', 'realEstate' => $stock] as $key => $repo) {
    $git = 'git -C ' . escapeshellarg($repo);
    $head = trim((string) shell_exec("$git rev-parse --verify HEAD"));
    $pin = $pins[$key];
    if ($key === 'realEstate') {
        // This pin is the required base of the checkout that contains this builder.
        exec("$git merge-base --is-ancestor -- " . escapeshellarg($pin) . ' HEAD', result_code: $status);
        if ($status !== 0) {
            throw new RuntimeException("Unable to verify realEstate base $pin at HEAD $head (git exit $status)");
        }
    } elseif ($head !== $pin) {
        throw new RuntimeException("Unexpected $key revision: $head");
    }
}

$output = "$root/build";
if (!is_dir($output)) {
    mkdir($output);
}

$realEstate = json_decode(file_get_contents("$stock/extension.json"), true, flags: JSON_THROW_ON_ERROR);
$realEstate['version'] = json_decode(file_get_contents("$stock/package.json"), true, flags: JSON_THROW_ON_ERROR)['version'];
$eli = json_decode(file_get_contents("$root/manifest.json"), true, flags: JSON_THROW_ON_ERROR);

function package(string $path, string $source, array $manifest, array $generated = []): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException("Cannot write $path");
    }

    $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $name = str_replace('\\', '/', substr($file->getPathname(), strlen($source) + 1));
        $zip->addFile($file->getPathname(), $name);
    }
    foreach ($generated as $name => $value) {
        $zip->addFromString($name, is_string($value) ? $value :
            json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n");
    }
    if (!$zip->close()) {
        throw new RuntimeException("Cannot finalize $path");
    }
    echo "$path\n";
}

package("$output/RealEstate-{$realEstate['version']}-eli.zip", "$stock/src", $realEstate);
$files = require "$root/metadata.php";
$logo = imagecreatefrompng("$root/src/files/client/custom/modules/eli-industrial-crm/res/bussel-realty.png");
if ($logo === false) {
    throw new RuntimeException('Cannot read the bundled Bussel Realty logo.');
}
foreach ([180, 192, 512] as $size) {
    $icon = imagecreatetruecolor($size, $size);
    imagefill($icon, 0, 0, imagecolorallocate($icon, 23, 38, 56));
    $height = (int) round($size * .84);
    $width = (int) round($height * imagesx($logo) / imagesy($logo));
    imagecopyresampled($icon, $logo, intdiv($size - $width, 2), intdiv($size - $height, 2),
        0, 0, $width, $height, imagesx($logo), imagesy($logo));
    ob_start();
    imagepng($icon);
    $files["files/client/custom/modules/eli-industrial-crm/res/eli-$size.png"] = ob_get_clean();
}
package("$output/EliIndustrialCRM-{$eli['version']}.zip", "$root/src", $eli, $files);
