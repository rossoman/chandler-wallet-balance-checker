<?php
// Invite link preview image (OpenGraph, 1200×630). Uses macOS system fonts.
//   php deploy/og/make-og-invite.php public/og-invite.png en [example.com]
//   php deploy/og/make-og-invite.php public/og-invite-ru.png ru [example.com]
$args = array_slice($argv, 1);
$out = $args[0] ?? '';
$locale = $args[1] ?? 'en';
$site = $args[2] ?? '';
if ($out === '' || !in_array($locale, ['en', 'ru'], true)) {
    fwrite(STDERR, "usage: php deploy/og/make-og-invite.php <out.png> <en|ru> [site-label]\n");
    exit(2);
}
$copy = [
    'en' => [
        'lead' => 'Invitation to your account',
        'lines' => [
            'Bitcoin & Ethereum balances — 270M addresses',
            'Bulk list checks and an unlimited API',
        ],
        'badge' => '30 days free',
    ],
    'ru' => [
        'lead' => 'Приглашение в личный кабинет',
        'lines' => [
            'Балансы Bitcoin и Ethereum — 270 млн адресов',
            'Пакетная проверка списков и безлимитный API',
        ],
        'badge' => '30 дней бесплатно',
    ],
][$locale];
$W = 1200; $H = 630;
$im = imagecreatetruecolor($W, $H);
imagealphablending($im, true);
// background: vertical gradient
for ($y = 0; $y < $H; $y++) {
    $t = $y / $H;
    $c = imagecolorallocate($im, (int) (15 + 8 * $t), (int) (17 + 10 * $t), (int) (23 + 18 * $t));
    imageline($im, 0, $y, $W, $y, $c);
}
// soft "coin" circles on the right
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
// ₿ and Ξ inside the circles
// ₿: Arial has no such glyph — draw a "B" with two strokes above and below
$glyph = imagecolorallocatealpha($im, 255, 255, 255, 60);
imagettftext($im, 120, 0, 935, 230, $glyph, $fontB, 'B');
foreach ([968, 998] as $x) { imagefilledrectangle($im, $x, 92, $x + 9, 112, $glyph); imagefilledrectangle($im, $x, 230, $x + 9, 250, $glyph); }
imagettftext($im, 110, 0, 1035, 475, imagecolorallocatealpha($im, 255, 255, 255, 60), $fontB, 'Ξ');
// accent bar
imagefilledrectangle($im, 80, 110, 92, 230, $acc);
imagettftext($im, 30, 0, 118, 150, $muted, $font, $copy['lead']);
imagettftext($im, 64, 0, 116, 228, $white, $fontB, 'Wallet Checker');
$y = 320;
foreach ($copy['lines'] as $l) {
    imagefilledellipse($im, 128, $y - 11, 12, 12, $acc);
    imagettftext($im, 30, 0, 150, $y, $white, $font, $l);
    $y += 58;
}
// badge: the rectangle is sized to the text
$box = imagettfbbox(32, 0, $fontB, $copy['badge']);
imagefilledrectangle($im, 116, 452, 140 + ($box[2] - $box[0]) + 27, 520, imagecolorallocatealpha($im, 74, 222, 128, 105));
imagettftext($im, 32, 0, 140, 499, $green, $fontB, $copy['badge']);
if ($site !== '') { imagettftext($im, 26, 0, 116, 585, $muted, $font, $site); }
imagepng($im, $out, 9);
echo "ok\n";
