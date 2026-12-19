<?php
// Картинка для превью приглашения (OpenGraph, 1200×630). Шрифты — системные macOS.
// php deploy/og/make-og-invite.php public/og-invite.png [example.com]
[$out, $site] = array_slice($argv, 1) + [1 => ""];
$W = 1200; $H = 630;
$im = imagecreatetruecolor($W, $H);
imagealphablending($im, true);
// фон: вертикальный градиент
for ($y = 0; $y < $H; $y++) {
    $t = $y / $H;
    $c = imagecolorallocate($im, (int) (15 + 8 * $t), (int) (17 + 10 * $t), (int) (23 + 18 * $t));
    imageline($im, 0, $y, $W, $y, $c);
}
// мягкие «монеты»-круги справа
$orange = [247, 147, 26]; $blue = [98, 126, 234];
foreach ([[980, 170, 300, $orange, 100], [1080, 430, 260, $blue, 105], [840, 470, 160, $orange, 115]] as [$cx, $cy, $d, $rgb, $alpha]) {
    imagefilledellipse($im, $cx, $cy, $d, $d, imagecolorallocatealpha($im, $rgb[0], $rgb[1], $rgb[2], $alpha));
}
$fontB = '/System/Library/Fonts/Supplemental/Arial Bold.ttf';
$font = '/System/Library/Fonts/Supplemental/Arial.ttf';
$white = imagecolorallocate($im, 240, 242, 245);
$muted = imagecolorallocate($im, 160, 168, 180);
$acc = imagecolorallocate($im, ...$orange);
$green = imagecolorallocate($im, 74, 222, 128);
// ₿ и Ξ в кругах
// ₿: в Arial его нет — рисуем «B» и две черты сверху и снизу
$glyph = imagecolorallocatealpha($im, 255, 255, 255, 60);
imagettftext($im, 120, 0, 935, 230, $glyph, $fontB, 'B');
foreach ([968, 998] as $x) { imagefilledrectangle($im, $x, 92, $x + 9, 112, $glyph); imagefilledrectangle($im, $x, 230, $x + 9, 250, $glyph); }
imagettftext($im, 110, 0, 1035, 475, imagecolorallocatealpha($im, 255, 255, 255, 60), $fontB, 'Ξ');
// акцентная полоса
imagefilledrectangle($im, 80, 110, 92, 230, $acc);
imagettftext($im, 30, 0, 118, 150, $muted, $font, 'Приглашение в личный кабинет');
imagettftext($im, 64, 0, 116, 228, $white, $fontB, 'Wallet Checker');
$lines = [
    'Балансы Bitcoin и Ethereum — 270 млн адресов',
    'Пакетная проверка списков и безлимитный API',
];
$y = 320;
foreach ($lines as $l) {
    imagefilledellipse($im, 128, $y - 11, 12, 12, $acc);
    imagettftext($im, 30, 0, 150, $y, $white, $font, $l);
    $y += 58;
}
// плашка «30 дней бесплатно»
imagefilledrectangle($im, 116, 452, 560, 520, imagecolorallocatealpha($im, 74, 222, 128, 105));
imagettftext($im, 32, 0, 140, 499, $green, $fontB, '30 дней бесплатно');
if ($site !== '') { imagettftext($im, 26, 0, 116, 585, $muted, $font, $site); }
imagepng($im, $out, 9);
echo "ok\n";
