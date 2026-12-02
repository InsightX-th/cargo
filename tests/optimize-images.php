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
        $mime === 'image/png' ? imagepng( $this->img, $path, 9 ) : imagejpeg( $this->img, $path, $this->quality );
        return [ 'path' => $path ];
    }
}
function wp_get_image_editor( $path ) { return new ISXM_Test_Image_Editor( $path ); }
if ( ! function_exists( 'get_post_type' ) ) { function get_post_type( $id ) { return $GLOBALS['isxm_t']['types'][ $id ] ?? false; } }
if ( ! function_exists( 'wp_parse_id_list' ) ) { function wp_parse_id_list( $list ) { return array_values( array_unique( array_filter( array_map( 'intval', preg_split( '/[\s,]+/', (string) $list ) ) ) ) ); } }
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

group( 'Upload hook follows the optimize_images setting' );
$offload = new ISXM_Offload();
make_jpeg( $big, 2400, 1200 );
isxm_test_configure( [], [ 'optimize_images' => false ] );
$offload->maybe_optimize_upload( [ 'file' => $big, 'url' => '', 'type' => 'image/jpeg' ] );
t( 'Off: upload left as is', dims( $big ) === '2400x1200' );
isxm_test_configure( [], [ 'optimize_images' => true ] );
$offload->maybe_optimize_upload( [ 'file' => $big, 'url' => '', 'type' => 'image/jpeg' ] );
t( 'On: upload capped at 1600px', dims( $big ) === '1600x800' );
make_jpeg( $big, 2400, 1200 );
$offload->maybe_optimize_upload( [ 'file' => $big, 'error' => 'too big' ] );
t( 'Failed upload ignored', dims( $big ) === '2400x1200' );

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

echo "\n{$GLOBALS['isxm_pass']} passed; {$GLOBALS['isxm_fail']} failed\n";
exit( $GLOBALS['isxm_fail'] ? 1 : 0 );
