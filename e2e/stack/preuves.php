<?php
// php stack/preuves.php <dossier results> <dossier cible> : captures en WebP allégé, sans les traces (elles contiennent des jetons de test).
[$_, $src, $dst] = $argv;
foreach (glob("$src/preuves/*/*/*.png") as $f) {
    [$project, $id, $name] = array_slice(explode('/', str_replace('\\', '/', $f)), -3);
    if (is_file("$dst/$project/$id/" . basename($name, ".png") . ".webp")) continue;
    $im = imagecreatefrompng($f); if (!$im) { echo "illisible : $f\n"; continue; }
    if (imagesx($im) > 1280) $im = imagescale($im, 1280);
    imagepalettetotruecolor($im); @mkdir("$dst/$project/$id", 0777, true);
    if (imagesy($im) > 16000) $im = imagecrop($im, ['x' => 0, 'y' => 0, 'width' => imagesx($im), 'height' => 16000]);
    imagewebp($im, "$dst/$project/$id/" . basename($name, '.png') . '.webp', 60);
}
