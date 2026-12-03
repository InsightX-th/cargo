<?php
/** php tests/optimize-images.php — "Optimize images on upload" (downscale + recompress the stored original). */
require __DIR__ . '/bootstrap.php';

if ( ! function_exists( 'imagecreatetruecolor' ) ) {
    echo "SKIP: GD not available\n";
    exit( 0 );
}

/** Minimal GD-backed stand-in for WP_Image_Editor (PNG/JPEG only). */
class ISXM_Test_Image_Editor {
    private $img;
    private $quality = 90;
    public function __construct( $path ) { $this->img = imagecreatefromstring( file_get_contents( $path ) ); }
    public function get_size() { return [ 'width' => imagesx( $this->img ), 'height' => imagesy( $this->img ) ]; }
    public function set_quality( $q ) { $this->quality = $q; }
    public function resize( $max_w, $max_h, $crop = false ) {
        $w = imagesx( $this->img ); $h = imagesy( $this->img );
        $r = min( $max_w / $w, $max_h / $h );
        $this->img = imagescale( $this->img, (int) round( $w * $r ), (int) round( $h * $r ) );
        return true;
    }
    public function save( $path, $mime ) {
        if ( ! empty( $GLOBALS['isxm_t']['broken_editor'] ) ) { // simulates an editor that writes a 1x1 image
            imagejpeg( imagecreatetruecolor( 1, 1 ), $path );
            return [ 'path' => $path ];
        }
        if ( $mime === 'image/png' ) {
            imagepng( $this->img, $path, 9 );
        } elseif ( $mime === 'image/webp' ) {
            imagewebp( $this->img, $path, $this->quality );
        } else {
            imagejpeg( $this->img, $path, $this->quality );
        }
        return [ 'path' => $path ];
    }
}
function wp_get_image_editor( $path ) { return new ISXM_Test_Image_Editor( $path ); }
if ( ! function_exists( 'get_post_type' ) ) { function get_post_type( $id ) { return $GLOBALS['isxm_t']['types'][ $id ] ?? false; } }
if ( ! function_exists( 'wp_get_post_parent_id' ) ) { function wp_get_post_parent_id( $id ) { return $GLOBALS['isxm_t']['parents'][ $id ] ?? 0; } }
if ( ! function_exists( 'wp_parse_id_list' ) ) { function wp_parse_id_list( $list ) { return array_values( array_unique( array_filter( array_map( 'intval', preg_split( '/[\s,]+/', (string) $list ) ) ) ) ); } }
if ( ! function_exists( 'wp_get_webp_info' ) ) { function wp_get_webp_info( $f ) { $h = (string) @file_get_contents( $f, false, null, 0, 16 ); return [ 'type' => substr( $h, 12, 4 ) === 'VP8L' ? 'lossless' : ( substr( $h, 12, 4 ) === 'VP8 ' || substr( $h, 12, 4 ) === 'VP8X' ? 'lossy' : false ) ]; } }
if ( ! function_exists( 'wp_attachment_is_image' ) ) { function wp_attachment_is_image( $id ) { return true; } }

/** Noisy JPEG (so a smaller re-encode is measurable) of $w x $h at quality $q. */
function make_jpeg( $path, $w, $h, $q = 100 ) {
    wp_mkdir_p( dirname( $path ) );
    $img = imagecreatetruecolor( $w, $h );
    mt_srand( 7 );
    for ( $i = 0; $i < $w * $h / 20; $i++ ) {
        imagesetpixel( $img, mt_rand( 0, $w - 1 ), mt_rand( 0, $h - 1 ), mt_rand( 0, 0xFFFFFF ) );
    }
    imagejpeg( $img, $path, $q );
    clearstatcache();
}
function dims( $path ) { $s = getimagesize( $path ); return $s[0] . 'x' . $s[1]; }

$dir = ISXM_TEST_UPLOADS . '/2026/12';

group( 'optimize_image_file()' );
$big = "$dir/big.jpg";
make_jpeg( $big, 2400, 1200 );
t( 'Larger than the cap: downscaled to 1600px, aspect kept', ISXM_Offload::optimize_image_file( $big ) && dims( $big ) === '1600x800', dims( $big ) );
t( 'Product cap: longest side 800px', ISXM_Offload::optimize_image_file( $big, 800 ) && dims( $big ) === '800x400', dims( $big ) );

$small = "$dir/small.jpg";
make_jpeg( $small, 600, 600, 100 );
$before = filesize( $small );
$replaced = ISXM_Offload::optimize_image_file( $small );
clearstatcache();
t( 'Under the cap: recompressed only, same dimensions, smaller', $replaced && dims( $small ) === '600x600' && filesize( $small ) < $before );

make_jpeg( $small, 600, 600, 10 );
$before = filesize( $small );
t( 'Re-encode not smaller: original kept untouched', ! ISXM_Offload::optimize_image_file( $small ) && filesize( $small ) === $before );
t( 'No temp file left behind', glob( "$dir/*.cargo-tmp.*" ) === [] );

file_put_contents( "$dir/doc.pdf", '%PDF-1.4' );
t( 'Non-image skipped', ! ISXM_Offload::optimize_image_file( "$dir/doc.pdf" ) );
t( 'Missing file skipped', ! ISXM_Offload::optimize_image_file( "$dir/nope.jpg" ) );

group( 'New attachment follows the optimize_images setting' );
$offload = new ISXM_Offload();
make_jpeg( $big, 2400, 1200 );
update_post_meta( 31, '_wp_attached_file', '2026/12/big.jpg' );
isxm_test_configure( [], [ 'optimize_images' => false ] );
$offload->maybe_optimize_new_attachment( 31 );
t( 'Off: upload left as is', dims( $big ) === '2400x1200' && ! get_post_meta( 31, ISXM_Offload::OPTIMIZED_META_KEY, true ) );
isxm_test_configure( [], [ 'optimize_images' => true ] );
update_post_meta( 31, '_wp_attached_file', '2026/12/big.jpg' );
$offload->maybe_optimize_new_attachment( 31 );
t( 'On: upload capped at 1600px and marked', dims( $big ) === '1600x800' && get_post_meta( 31, ISXM_Offload::OPTIMIZED_META_KEY, true ) === '1600:0' );
update_post_meta( 32, '_wp_attached_file', '2026/12/missing.jpg' );
$offload->maybe_optimize_new_attachment( 32 );
t( 'Missing file ignored', ! get_post_meta( 32, ISXM_Offload::OPTIMIZED_META_KEY, true ) );

group( 'Uploaded from a product screen: product size at once, not recompressed on Set' );
isxm_test_configure( [], [ 'optimize_images' => true, 'optimize_max_dimension' => 1200, 'optimize_product_max' => 600 ] );
$GLOBALS['isxm_t']['types']   = [ 7 => 'product', 8 => 'page' ];
$GLOBALS['isxm_t']['parents'] = [ 33 => 7, 34 => 8 ];
make_jpeg( "$dir/p33.jpg", 1000, 1000 );
make_jpeg( "$dir/p34.jpg", 1000, 1000 );
update_post_meta( 33, '_wp_attached_file', '2026/12/p33.jpg' );
update_post_meta( 34, '_wp_attached_file', '2026/12/p34.jpg' );
$offload->maybe_optimize_new_attachment( 33 );
$offload->maybe_optimize_new_attachment( 34 );
t( 'Parent is a product: 600px right away', dims( "$dir/p33.jpg" ) === '600x600' && get_post_meta( 33, ISXM_Offload::OPTIMIZED_META_KEY, true ) === '600:0', dims( "$dir/p33.jpg" ) );
t( 'Parent is a page: general cap (1000px kept)', dims( "$dir/p34.jpg" ) === '1000x1000' && get_post_meta( 34, ISXM_Offload::OPTIMIZED_META_KEY, true ) === '1200:0' );
clearstatcache(); $before = filesize( "$dir/p33.jpg" );
$offload->maybe_optimize_product_images( 1, 7, '_thumbnail_id', '33' );
clearstatcache();
t( 'Set product image afterwards: skipped, file untouched', filesize( "$dir/p33.jpg" ) === $before );

group( 'A broken editor result never replaces the file' );
make_jpeg( $big, 2400, 1200 );
clearstatcache(); $before = filesize( $big );
$GLOBALS['isxm_t']['broken_editor'] = true;
t( 'Editor wrote 1x1: rejected', ! ISXM_Offload::optimize_image_file( $big, 1200 ) );
clearstatcache();
t( 'Original kept, no temp left', dims( $big ) === '2400x1200' && filesize( $big ) === $before && glob( "$dir/*.cargo-tmp.*" ) === [] );
$GLOBALS['isxm_t']['broken_editor'] = false;

group( 'Product images are capped at 800px once' );
isxm_test_configure( [], [ 'optimize_images' => true ] );
make_jpeg( $small, 600, 600, 10 ); // already small: no metadata regeneration needed
update_post_meta( 11, '_wp_attached_file', '2026/12/small.jpg' );
$GLOBALS['isxm_t']['types'] = [ 5 => 'post', 6 => 'product' ];
$offload->maybe_optimize_product_images( 1, 5, '_thumbnail_id', '11' );
t( 'Featured image of a post: not a product image', get_post_meta( 11, ISXM_Offload::OPTIMIZED_META_KEY, true ) === '' || get_post_meta( 11, ISXM_Offload::OPTIMIZED_META_KEY, true ) === null );
$offload->maybe_optimize_product_images( 1, 6, '_product_image_gallery', '11,12' );
t( 'Product gallery image marked with the 800px cap', (int) get_post_meta( 11, ISXM_Offload::OPTIMIZED_META_KEY, true ) === 800 );
t( 'Already optimized at that cap: skipped (no second lossy pass)', ! ISXM_Offload::optimize_attachment( 11, 800 ) );
isxm_test_configure( [], [ 'optimize_images' => false ] );
update_post_meta( 13, '_wp_attached_file', '2026/12/small.jpg' );
$offload->maybe_optimize_product_images( 1, 6, '_thumbnail_id', '13' );
t( 'Setting off: product image untouched', ! get_post_meta( 13, ISXM_Offload::OPTIMIZED_META_KEY, true ) );

group( 'Sizes come from the settings dropdowns' );
isxm_test_configure( [], [ 'optimize_images' => true, 'optimize_max_dimension' => 1200, 'optimize_product_max' => 600 ] );
t( 'Chosen caps are used', ISXM_Offload::optimize_max() === 1200 && ISXM_Offload::optimize_product_max() === 600 );
make_jpeg( $big, 2400, 1200 );
update_post_meta( 35, '_wp_attached_file', '2026/12/big.jpg' );
$offload->maybe_optimize_new_attachment( 35 );
t( 'Upload capped at the chosen 1200px', dims( $big ) === '1200x600', dims( $big ) );
update_post_meta( 14, '_wp_attached_file', '2026/12/small.jpg' );
$GLOBALS['isxm_t']['types'] = [ 6 => 'product' ]; // group() resets state
$offload->maybe_optimize_product_images( 1, 6, '_thumbnail_id', '14' );
t( 'Product image marker records the chosen 600px cap', get_post_meta( 14, ISXM_Offload::OPTIMIZED_META_KEY, true ) === '600:0' );
isxm_test_configure( [], [ 'optimize_max_dimension' => 1234, 'optimize_product_max' => 99999 ] );
t( 'Value outside the choices falls back to the default', ISXM_Offload::optimize_max() === 1600 && ISXM_Offload::optimize_product_max() === 800 );
t( 'Target KB clamped to 0..5000', ISXM_Offload::clamp_target_kb( '-5' ) === 0 && ISXM_Offload::clamp_target_kb( '99999' ) === 5000 && ISXM_Offload::clamp_target_kb( 'abc' ) === 0 && ISXM_Offload::clamp_target_kb( '150' ) === 150 );

group( 'Target file size' );
make_jpeg( $big, 1600, 1600, 100 );
$q80 = "$dir/q80.jpg"; copy( $big, $q80 ); ISXM_Offload::optimize_image_file( $q80, 1600 ); clearstatcache();
$target_kb = (int) floor( filesize( $q80 ) / 1024 * 0.8 ); // below what quality 80 gives
ISXM_Offload::optimize_image_file( $big, 1600, $target_kb ); clearstatcache();
t( "Quality steps down until the file fits $target_kb KB", filesize( $big ) <= $target_kb * 1024, (int) ( filesize( $big ) / 1024 ) . ' KB' );
make_jpeg( $big, 1600, 1600, 100 );
$q50 = new ISXM_Test_Image_Editor( $big ); $q50->set_quality( 50 ); $q50->save( "$dir/q50.jpg", 'image/jpeg' );
ISXM_Offload::optimize_image_file( $big, 1600, 1 ); clearstatcache();
t( 'Unreachable target: stops at quality 50, never below', filesize( $big ) === filesize( "$dir/q50.jpg" ), filesize( $big ) . ' vs ' . filesize( "$dir/q50.jpg" ) );
t( 'No temp file left behind', glob( "$dir/*.cargo-tmp.*" ) === [] );

group( 'Changed settings re-optimize, same settings do not' );
update_post_meta( 15, '_wp_attached_file', '2026/12/small.jpg' );
update_post_meta( 15, ISXM_Offload::OPTIMIZED_META_KEY, 800 ); // v1.1.7 marker
ISXM_Offload::optimize_attachment( 15, 800, 100 );
t( 'Old marker + new target KB: runs again and records it', get_post_meta( 15, ISXM_Offload::OPTIMIZED_META_KEY, true ) === '800:100' );
update_post_meta( 15, ISXM_Offload::OPTIMIZED_META_KEY, '800:100' );
t( 'Same settings: skipped', ! ISXM_Offload::optimize_attachment( 15, 800, 100 ) && ! ISXM_Offload::optimize_attachment( 15, 1000, 200 ) );
ISXM_Offload::optimize_attachment( 15, 600, 100 );
t( 'Smaller cap: runs again', get_post_meta( 15, ISXM_Offload::OPTIMIZED_META_KEY, true ) === '600:100' );

group( 'Re-optimize existing images (button step)' );
isxm_test_configure( [], [ 'optimize_images' => true, 'optimize_max_dimension' => 1200, 'optimize_product_max' => 600, 'optimize_target_kb' => 0 ] );
make_jpeg( "$dir/r21.jpg", 2000, 1000 );
make_jpeg( "$dir/r22.jpg", 2000, 2000 );
make_jpeg( "$dir/r23.jpg", 2000, 1000 );
foreach ( [ 21, 22, 23 ] as $id ) update_post_meta( $id, '_wp_attached_file', "2026/12/r$id.jpg" );
update_post_meta( 22, ISXM_Offload::OPTIMIZED_META_KEY, '800:0' ); // done at the old product cap
$GLOBALS['isxm_t']['optimize_regen'] = 0;
// optimize_attachment() regenerates metadata after a replace; stub it here.
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', sys_get_temp_dir() . '/isxm_wp/' );
wp_mkdir_p( ABSPATH . 'wp-admin/includes' );
file_put_contents( ABSPATH . 'wp-admin/includes/image.php', '<?php if ( ! function_exists( "wp_generate_attachment_metadata" ) ) { function wp_generate_attachment_metadata( $id, $f ) { $GLOBALS["isxm_t"]["optimize_regen"]++; return []; } } if ( ! function_exists( "wp_update_attachment_metadata" ) ) { function wp_update_attachment_metadata( $id, $m ) { return true; } }' );
$r = ISXM_Offload::reoptimize_ids( [ 21, 22, 23 ], [ 22 => true ], 0 );
t( 'Zero budget still makes progress (one image per step)', $r['processed'] === 1 && $r['after'] === 21 );
$r = ISXM_Offload::reoptimize_ids( [ 22, 23 ], [ 22 => true ], 60 );
t( 'Rest of the batch done, cursor at the last ID', $r['processed'] === 2 && $r['after'] === 23 && $r['replaced'] === 2 );
t( 'Ordinary image capped at the 1200px setting', dims( "$dir/r21.jpg" ) === '1200x600' && dims( "$dir/r23.jpg" ) === '1200x600', dims( "$dir/r21.jpg" ) );
t( 'Product image re-done at the new 600px cap', dims( "$dir/r22.jpg" ) === '600x600' && get_post_meta( 22, ISXM_Offload::OPTIMIZED_META_KEY, true ) === '600:0', dims( "$dir/r22.jpg" ) );
t( 'Metadata refreshed for each replaced file', $GLOBALS['isxm_t']['optimize_regen'] === 3 );
$r = ISXM_Offload::reoptimize_ids( [ 21, 22, 23 ], [ 22 => true ], 60 );
t( 'Second run: everything already matches, nothing replaced', $r['processed'] === 3 && $r['replaced'] === 0 );

group( 'Lossless WebP is recompressed lossy' );
if ( defined( 'IMG_WEBP_LOSSLESS' ) && function_exists( 'imagewebp' ) ) {
    $ll  = "$dir/lossless.webp";
    $img = imagecreatetruecolor( 800, 800 );
    // Photo-like: smooth gradients with slight noise (lossless is big, lossy small).
    mt_srand( 3 );
    for ( $y = 0; $y < 800; $y++ ) {
        for ( $x = 0; $x < 800; $x++ ) {
            $n = mt_rand( -6, 6 );
            imagesetpixel( $img, $x, $y, imagecolorallocate( $img, max( 0, min( 255, (int) ( $x / 3.2 ) + $n ) ), max( 0, min( 255, (int) ( $y / 3.2 ) + $n ) ), max( 0, min( 255, 128 + $n ) ) ) );
        }
    }
    imagewebp( $img, $ll, IMG_WEBP_LOSSLESS );
    clearstatcache();
    $before = filesize( $ll );
    t( 'Fixture is lossless', wp_get_webp_info( $ll )['type'] === 'lossless' );
    t( 'Recompressed: smaller and now lossy', ISXM_Offload::optimize_image_file( $ll, 1600 ) && filesize( $ll ) < $before && wp_get_webp_info( $ll )['type'] === 'lossy', $before . ' -> ' . filesize( $ll ) );
    t( 'Lossy intermediate removed', glob( "$dir/*.cargo-lossy.*" ) === [] && glob( "$dir/*.cargo-tmp.*" ) === [] );
} else {
    echo "  SKIP (no IMG_WEBP_LOSSLESS in this PHP)\n";
}

echo "\n{$GLOBALS['isxm_pass']} passed; {$GLOBALS['isxm_fail']} failed\n";
exit( $GLOBALS['isxm_fail'] ? 1 : 0 );
