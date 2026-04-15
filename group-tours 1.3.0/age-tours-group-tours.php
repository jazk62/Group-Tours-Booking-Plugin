<?php
/**
 * Plugin Name: Age Tours — Group Tours Manager
 * Description: Custom post type and display system for group tours with modal flyer view.
 * Version:     1.3.0
 * Author:      Jazib Kabir
 * Text Domain: age-tours
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'GT_PLUGIN_URL',  plugin_dir_url( __FILE__ ) );
define( 'GT_PLUGIN_PATH', plugin_dir_path( __FILE__ ) );

/* ============================================================
   1. REGISTER CUSTOM POST TYPE
   ============================================================ */
add_action( 'init', function () {
    register_post_type( 'group_tour', [
        'labels' => [
            'name'               => 'Group Tours',
            'singular_name'      => 'Group Tour',
            'add_new'            => 'Add New Tour',
            'add_new_item'       => 'Add New Group Tour',
            'edit_item'          => 'Edit Group Tour',
            'new_item'           => 'New Group Tour',
            'view_item'          => 'View Group Tour',
            'search_items'       => 'Search Group Tours',
            'not_found'          => 'No tours found',
            'not_found_in_trash' => 'No tours found in trash',
            'menu_name'          => 'Group Tours',
        ],
        'public'         => true,
        'has_archive'    => false,   // No archive page needed — cards shown via shortcode
        'publicly_queryable' => true,
        'show_in_menu'   => true,
        'menu_icon'      => 'dashicons-palmtree',
        'menu_position'  => 5,
        'supports'       => [ 'title', 'thumbnail' ],
        'rewrite'        => [ 'slug' => 'group-tours' ],
        'show_in_rest'   => false,
    ] );
} );

/* ============================================================
   2. ENQUEUE FRONTEND ASSETS
   ============================================================ */
add_action( 'wp_enqueue_scripts', function () {
    if ( ! gt_page_has_shortcode() ) return;

    wp_enqueue_style(
        'age-tours-group-tours',
        GT_PLUGIN_URL . 'assets/group-tours.css',
        [],
        '1.1.0'
    );

    wp_enqueue_script(
        'age-tours-group-tours-modal',
        GT_PLUGIN_URL . 'assets/group-tours-modal.js',
        [],
        '1.1.0',
        true   // load in footer
    );

    // Pass ajaxurl + nonce to JS
    wp_localize_script( 'age-tours-group-tours-modal', 'gtAjax', [
        'ajaxurl' => admin_url( 'admin-ajax.php' ),
        'nonce'   => wp_create_nonce( 'gt_modal_nonce' ),
    ] );
} );

function gt_page_has_shortcode() {
    global $post;
    return is_a( $post, 'WP_Post' ) && has_shortcode( $post->post_content, 'group_tours' );
}

/* ============================================================
   3. AJAX HANDLER — returns flyer HTML for the modal
   ============================================================ */
add_action( 'wp_ajax_gt_get_tour',        'gt_ajax_get_tour' );
add_action( 'wp_ajax_nopriv_gt_get_tour', 'gt_ajax_get_tour' );

function gt_ajax_get_tour() {
    check_ajax_referer( 'gt_modal_nonce', 'nonce' );

    $tour_id = intval( $_POST['tour_id'] ?? 0 );
    if ( ! $tour_id || get_post_type( $tour_id ) !== 'group_tour' ) {
        wp_send_json_error( [ 'message' => 'Invalid tour.' ] );
    }

    ob_start();
    gt_render_flyer( $tour_id );
    $html = ob_get_clean();

    wp_send_json_success( [ 'html' => $html ] );
}


// Load more AJAX
add_action( 'wp_ajax_gt_load_more',        'gt_ajax_load_more' );
add_action( 'wp_ajax_nopriv_gt_load_more', 'gt_ajax_load_more' );

function gt_ajax_load_more() {
    check_ajax_referer( 'gt_modal_nonce', 'nonce' );

    $page     = max( 1, intval( $_POST['page']     ?? 1 ) );
    $per_page = max( 1, intval( $_POST['per_page'] ?? 6 ) );
    $featured = sanitize_text_field( $_POST['featured'] ?? '' );
    $ids_raw  = sanitize_text_field( $_POST['ids']      ?? '' );

    $args = [
        'post_type'      => 'group_tour',
        'post_status'    => 'publish',
        'posts_per_page' => $per_page,
        'paged'          => $page,
    ];

    if ( ! empty( $ids_raw ) ) {
        $ids = array_filter( array_map( 'intval', explode( ',', $ids_raw ) ) );
        $args['post__in']       = $ids;
        $args['orderby']        = 'post__in';
        $args['posts_per_page'] = count( $ids );
    }

    if ( $featured === 'yes' ) {
        $args['meta_query'] = [ [ 'key' => '_gt_featured', 'value' => '1' ] ];
    }

    $query = new WP_Query( $args );

    if ( ! $query->have_posts() ) {
        wp_send_json_success( [ 'html' => '', 'has_more' => false, 'remaining' => 0 ] );
    }

    ob_start();
    while ( $query->have_posts() ) {
        $query->the_post();
        echo gt_render_card( get_the_ID() );
    }
    $html = ob_get_clean();
    wp_reset_postdata();

    $remaining = max( 0, $query->found_posts - ( $page * $per_page ) );

    wp_send_json_success( [
        'html'      => $html,
        'has_more'  => $page < $query->max_num_pages,
        'remaining' => $remaining,
    ] );
}


/* ============================================================
   . AJAX Handler - Send Emails to Admin and User
   ============================================================ */
add_action( 'wp_ajax_gt_submit_booking',        'gt_ajax_submit_booking' );
add_action( 'wp_ajax_nopriv_gt_submit_booking', 'gt_ajax_submit_booking' );

function gt_ajax_submit_booking() {
    check_ajax_referer( 'gt_modal_nonce', 'nonce' );

    $tour_id      = intval( $_POST['tour_id']      ?? 0 );
    $name         = sanitize_text_field( $_POST['name']         ?? '' );
    $email        = sanitize_email(      $_POST['email']        ?? '' );
    $phone        = sanitize_text_field( $_POST['phone']        ?? '' );
    $participants = intval(              $_POST['participants']  ?? 1 );
    $message      = sanitize_textarea_field( $_POST['message']  ?? '' );

    if ( ! $tour_id || ! $name || ! is_email( $email ) ) {
        wp_send_json_error( [ 'message' => 'Please fill in all required fields with a valid email.' ] );
    }

    $tour_title   = get_the_title( $tour_id );
    $departs      = get_post_meta( $tour_id, '_gt_departs',  true );
    $duration     = get_post_meta( $tour_id, '_gt_duration', true );
    $price        = get_post_meta( $tour_id, '_gt_price',    true );
    $admin_email  = get_option( 'admin_email' );
    $site_name    = get_bloginfo( 'name' );
    $total        = $price ? '$' . number_format( (float) $price * $participants ) : 'TBD';

    // ── Email to Admin ──
    $admin_subject = "New Booking Request: {$tour_title}";
    $admin_body    = "
        <div style='font-family:sans-serif;max-width:600px;margin:0 auto;'>
            <div style='background:#1E293B;padding:28px 32px;border-radius:12px 12px 0 0;'>
                <h2 style='color:#aaed2b;margin:0;font-size:22px;'>New Booking Request</h2>
                <p style='color:rgba(255,255,255,0.6);margin:6px 0 0;font-size:14px;'>{$site_name}</p>
            </div>
            <div style='background:#f8fafc;padding:28px 32px;border-radius:0 0 12px 12px;border:1px solid #e2e8f0;'>
                <h3 style='color:#1E293B;margin:0 0 20px;font-size:16px;border-bottom:2px solid #00C4CC;padding-bottom:10px;'>Tour Details</h3>
                <table style='width:100%;font-size:14px;color:#334155;border-collapse:collapse;margin-bottom:24px;'>
                    <tr><td style='padding:8px 0;color:#64748b;width:140px;'>Tour</td><td style='padding:8px 0;font-weight:600;'>{$tour_title}</td></tr>
                    <tr><td style='padding:8px 0;color:#64748b;'>Departs</td><td style='padding:8px 0;'>" . esc_html($departs) . "</td></tr>
                    <tr><td style='padding:8px 0;color:#64748b;'>Duration</td><td style='padding:8px 0;'>" . esc_html($duration) . "</td></tr>
                    <tr><td style='padding:8px 0;color:#64748b;'>Participants</td><td style='padding:8px 0;font-weight:600;'>{$participants} person" . ($participants > 1 ? 's' : '') . "</td></tr>
                    <tr><td style='padding:8px 0;color:#64748b;'>Est. Total</td><td style='padding:8px 0;font-weight:700;color:#336DBF;font-size:16px;'>{$total}</td></tr>
                </table>
                <h3 style='color:#1E293B;margin:0 0 20px;font-size:16px;border-bottom:2px solid #00C4CC;padding-bottom:10px;'>Customer Details</h3>
                <table style='width:100%;font-size:14px;color:#334155;border-collapse:collapse;margin-bottom:24px;'>
                    <tr><td style='padding:8px 0;color:#64748b;width:140px;'>Full Name</td><td style='padding:8px 0;font-weight:600;'>" . esc_html($name) . "</td></tr>
                    <tr><td style='padding:8px 0;color:#64748b;'>Email</td><td style='padding:8px 0;'><a href='mailto:{$email}' style='color:#336DBF;'>{$email}</a></td></tr>
                    <tr><td style='padding:8px 0;color:#64748b;'>Phone</td><td style='padding:8px 0;'>" . esc_html($phone) . "</td></tr>
                </table>
                " . ( $message ? "<h3 style='color:#1E293B;margin:0 0 12px;font-size:16px;border-bottom:2px solid #00C4CC;padding-bottom:10px;'>Message</h3><p style='color:#334155;font-size:14px;line-height:1.7;background:#fff;padding:14px;border-radius:8px;border:1px solid #e2e8f0;margin:0;'>" . esc_html($message) . "</p>" : '' ) . "
            </div>
        </div>
    ";

    // ── Email to Customer ──
    $customer_subject = "Your Booking Request — {$tour_title}";
    $customer_body    = "
        <div style='font-family:sans-serif;max-width:600px;margin:0 auto;'>
            <div style='background:#1E293B;padding:28px 32px;border-radius:12px 12px 0 0;'>
                <h2 style='color:#aaed2b;margin:0;font-size:22px;'>{$site_name}</h2>
                <p style='color:rgba(255,255,255,0.6);margin:6px 0 0;font-size:14px;'>Booking Request Received</p>
            </div>
            <div style='background:#f8fafc;padding:32px;border-radius:0 0 12px 12px;border:1px solid #e2e8f0;'>
                <p style='font-size:16px;color:#1E293B;margin:0 0 8px;'>Hi <strong>" . esc_html($name) . "</strong>,</p>
                <p style='font-size:15px;color:#334155;line-height:1.7;margin:0 0 24px;'>Thank you for your interest in <strong>{$tour_title}</strong>. We have received your booking request and our team will be in touch with you very soon to confirm participant details and walk you through the available payment options to complete your booking.</p>
                <div style='background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:20px 24px;margin-bottom:24px;'>
                    <p style='font-size:12px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#00C4CC;margin:0 0 14px;'>Your Request Summary</p>
                    <table style='width:100%;font-size:14px;color:#334155;border-collapse:collapse;'>
                        <tr><td style='padding:7px 0;color:#64748b;width:140px;'>Tour</td><td style='font-weight:600;'>{$tour_title}</td></tr>
                        <tr><td style='padding:7px 0;color:#64748b;'>Departs</td><td>" . esc_html($departs) . "</td></tr>
                        <tr><td style='padding:7px 0;color:#64748b;'>Duration</td><td>" . esc_html($duration) . "</td></tr>
                        <tr><td style='padding:7px 0;color:#64748b;'>Participants</td><td><strong>{$participants}</strong> person" . ($participants > 1 ? 's' : '') . "</td></tr>
                        <tr><td style='padding:7px 0;color:#64748b;'>Est. Total</td><td style='font-weight:700;color:#336DBF;font-size:15px;'>{$total}</td></tr>
                    </table>
                </div>
                <p style='font-size:14px;color:#64748b;line-height:1.7;margin:0 0 24px;'>If you have any urgent questions in the meantime, feel free to reply to this email and we will get back to you as soon as possible.</p>
                <p style='font-size:14px;color:#334155;margin:0;'>Warm regards,<br><strong style='color:#1E293B;'>{$site_name} Team</strong></p>
            </div>
        </div>
    ";

    $headers = [ 'Content-Type: text/html; charset=UTF-8' ];

    $admin_sent    = wp_mail( $admin_email, $admin_subject, $admin_body, $headers );
    $customer_sent = wp_mail( $email, $customer_subject, $customer_body, array_merge( $headers, [ "Reply-To: {$admin_email}" ] ) );

    if ( $admin_sent ) {
        wp_send_json_success( [ 'message' => 'Booking request sent successfully.' ] );
    } else {
        wp_send_json_error( [ 'message' => 'Something went wrong. Please try again or contact us directly.' ] );
    }
}


/* ============================================================
   4. FLYER RENDER FUNCTION
   ============================================================ */
function gt_render_flyer( $id ) {
    $meta        = fn( $k ) => get_post_meta( $id, '_gt_' . $k, true );
    $itin        = get_post_meta( $id, '_gt_itinerary',  true ) ?: [];
    $highs       = get_post_meta( $id, '_gt_highlights', true ) ?: [];
    $incs        = get_post_meta( $id, '_gt_includes',   true ) ?: [];
    $price       = $meta( 'price' );
    $btn_lbl     = $meta( 'btn_label' ) ?: 'Reserve My Spot';
    $thumb       = get_the_post_thumbnail_url( $id, 'medium_large' );
    $spots_total = intval( $meta('spots_total') );
    $spots_taken = intval( $meta('spots_taken') );
    $flyer_remaining = $spots_total > 0 ? max( 0, $spots_total - $spots_taken ) : null;
    $fully_booked    = $flyer_remaining !== null && $flyer_remaining === 0;
    ?>
    <div class="gt-flyer">

        <!-- LEFT PANEL -->
        <div class="gt-flyer__left">
            <?php if ( $meta('featured') === '1' ) : ?>
                <div class="gt-flyer__badge">Featured Departure</div>
            <?php endif; ?>
            <?php if ( $thumb ) : ?>
                <img class="gt-flyer__thumb" src="<?= esc_url( $thumb ) ?>" alt="<?= esc_attr( get_the_title( $id ) ) ?>">
            <?php endif; ?>
            <h2 class="gt-flyer__title"><?= esc_html( get_the_title( $id ) ) ?></h2>
            <?php if ( $meta('destination') ) : ?>
                <div class="gt-flyer__dest">🌍 <?= esc_html( $meta('destination') ) ?></div>
            <?php endif; ?>
			<?php
			$deadline       = $meta('deadline');
			$deadline_label = $meta('deadline_label');
			if ( $deadline ) {
				$days_left = (int) ceil( ( strtotime($deadline) - time() ) / 86400 );
				$is_urgent = $days_left <= 7;
			}
			?>
			<?php if ( $deadline_label || $deadline ) : ?>
			<div class="gt-flyer__deadline <?= ( $deadline && $is_urgent ) ? 'gt-deadline--urgent' : '' ?>">
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>
				<?= esc_html( $deadline_label ?: 'Book by ' . date('M j', strtotime($deadline)) ) ?>
				<?php if ( $deadline && $is_urgent ) : ?>
					<span class="gt-deadline-badge"><?= $days_left ?> day<?= $days_left !== 1 ? 's' : '' ?> left</span>
				<?php endif; ?>
			</div>
			<?php endif; ?>
            <div class="gt-flyer__chips">
                <?php foreach ( ['departs' => 'Departs', 'duration' => 'Duration', 'group_size' => 'Group Size'] as $key => $label ) : ?>
                    <?php if ( $meta( $key ) ) : ?>
                        <div class="gt-flyer__chip">
                            <span class="gt-flyer__chip-lbl"><?= $label ?></span>
                            <span class="gt-flyer__chip-val"><?= esc_html( $meta( $key ) ) ?></span>
                        </div>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
			<?php
			$spots_total = intval( $meta('spots_total') );
			$spots_taken = intval( $meta('spots_taken') );
			$remaining   = $spots_total > 0 ? max( 0, $spots_total - $spots_taken ) : null;
			?>
			<?php if ( $remaining !== null ) : ?>
			<div class="gt-flyer__spots <?= $remaining <= 3 ? 'gt-spots--critical' : ( $remaining <= 7 ? 'gt-spots--low' : '' ) ?>">
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
				<span><strong><?= $remaining ?></strong> spot<?= $remaining !== 1 ? 's' : '' ?> remaining</span>
				<?php if ( $remaining === 0 ) : ?>
					<span class="gt-spots-badge">Fully Booked</span>
				<?php elseif ( $remaining <= 3 ) : ?>
					<span class="gt-spots-badge">Almost Full</span>
				<?php endif; ?>
			</div>
			<?php endif; ?>
            <?php if ( $price ) : ?>
                <div class="gt-flyer__price-row">
                    <span class="gt-flyer__from">from</span>
                    <span class="gt-flyer__price">$<?= esc_html( number_format( (float) $price ) ) ?></span>
                    <span class="gt-flyer__pp">per person</span>
                </div>
            <?php endif; ?>
            <a href="#" class="gt-flyer__btn"
               data-spots-remaining="<?= $flyer_remaining !== null ? $flyer_remaining : '' ?>"
               <?= $fully_booked ? 'style="display:none;"' : '' ?>>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
                <?= esc_html( $btn_lbl ) ?>
            </a>
        </div>

        <!-- RIGHT PANEL -->
        <div class="gt-flyer__right">
            <div class="gt-flyer__tabs">
                <button class="gt-tab-btn active" data-tab="itinerary">📍 Itinerary</button>
                <button class="gt-tab-btn"        data-tab="highlights">✦ Highlights</button>
                <button class="gt-tab-btn"        data-tab="includes">✓ Includes</button>
            </div>

            <!-- Itinerary -->
            <div class="gt-tab-panel active" id="gt-panel-itinerary">
                <?php if ( empty( $itin ) ) : ?>
                    <p style="color:rgba(255,255,255,0.4);font-size:14px;">No itinerary added yet.</p>
                <?php else : ?>
                    <?php foreach ( $itin as $day ) : ?>
                    <div class="gt-itin-day">
                        <div class="gt-itin-dot"><?= esc_html( $day['day'] ) ?></div>
                        <div>
                            <?php if ( ! empty( $day['sublabel'] ) ) : ?>
                                <div class="gt-itin-sublabel"><?= esc_html( $day['sublabel'] ) ?></div>
                            <?php endif; ?>
                            <div class="gt-itin-title"><?= esc_html( $day['title'] ) ?></div>
                            <?php if ( ! empty( $day['desc'] ) ) : ?>
                                <div class="gt-itin-desc"><?= esc_html( $day['desc'] ) ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

			<!-- Highlights -->
			<div class="gt-tab-panel" id="gt-panel-highlights">
				<div class="gt-highlights-grid">
					<?php if ( empty( $highs ) ) : ?>
						<p style="color:rgba(255,255,255,0.4);font-size:14px;">No highlights added yet.</p>
					<?php else : ?>
						<?php foreach ( $highs as $h ) : ?>
						<div class="gt-highlight-item">
							<div class="gt-highlight-check">
								<svg viewBox="0 0 12 10" fill="none"><path d="M1 5l3.5 3.5L11 1" stroke="#fff" stroke-width="2" stroke-linecap="round"/></svg>
							</div>
							<div>
								<div class="gt-highlight-title"><?= esc_html( $h['title'] ) ?></div>
								<div class="gt-highlight-desc"><?= esc_html( $h['desc'] ) ?></div>
							</div>
						</div>
						<?php endforeach; ?>
					<?php endif; ?>
				</div>
			</div>

            <!-- Includes -->
            <div class="gt-tab-panel" id="gt-panel-includes">
                <div class="gt-includes-list">
                    <?php if ( empty( $incs ) ) : ?>
                        <p style="color:rgba(255,255,255,0.4);font-size:14px;">No includes added yet.</p>
                    <?php else : ?>
                        <?php foreach ( $incs as $inc ) :
                            $excl = ( $inc['type'] ?? '' ) === 'excluded';
                        ?>
                        <div class="gt-inc-item<?= $excl ? ' excluded' : '' ?>">
                            <div class="gt-inc-check">
                                <?php if ( ! $excl ) : ?>
                                    <svg viewBox="0 0 12 10" fill="none"><path d="M1 5l3.5 3.5L10 1" stroke="#fff" stroke-width="2" stroke-linecap="round"/></svg>
                                <?php endif; ?>
                            </div>
                            <?= esc_html( $inc['item'] ) ?>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

    </div>
    <?php
}

/* ============================================================
   5. SHORTCODE  [group_tours]
   ============================================================ */
   
function gt_render_card( $id ) {
    $meta  = fn( $k ) => get_post_meta( $id, '_gt_' . $k, true );
    $price = $meta( 'price' );
    $thumb = get_the_post_thumbnail_url( $id, 'medium_large' );
    ob_start();
    ?>
    <div class="gt-tour-card">
        <div class="gt-tour-card__thumb">
            <?php if ( $thumb ) : ?>
                <img src="<?= esc_url( $thumb ) ?>" alt="<?= esc_attr( get_the_title( $id ) ) ?>">
            <?php endif; ?>
            <?php if ( $meta('featured') === '1' ) : ?>
                <div class="gt-tour-card__badge">Featured</div>
            <?php endif; ?>
        </div>
        <div class="gt-tour-card__body">
            <?php if ( $meta('destination') ) : ?>
                <div class="gt-tour-card__dest"><?= esc_html( $meta('destination') ) ?></div>
            <?php endif; ?>
			<?php
		$deadline       = $meta('deadline');
		$deadline_label = $meta('deadline_label');
		$is_urgent      = false;

		if ( $deadline ) {
			$days_left = (int) ceil( ( strtotime($deadline) - time() ) / 86400 );
			$is_urgent = $days_left <= 7; // highlight if 7 days or fewer remain
		}
		?>
		<?php if ( $deadline_label || $deadline ) : ?>
		<div class="gt-tour-card__deadline <?= $is_urgent ? 'gt-deadline--urgent' : '' ?>">
			<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>
			<?= esc_html( $deadline_label ?: 'Book by ' . date('M j', strtotime($deadline)) ) ?>
			<?php if ( $deadline && $is_urgent ) : ?>
				<span class="gt-deadline-badge"><?= $days_left ?> day<?= $days_left !== 1 ? 's' : '' ?> left</span>
			<?php endif; ?>
		</div>
		<?php endif; ?>
		<?php
			$spots_total = intval( $meta('spots_total') );
			$spots_taken = intval( $meta('spots_taken') );
			$remaining   = $spots_total > 0 ? max( 0, $spots_total - $spots_taken ) : null;
			?>
			<?php if ( $remaining !== null ) : ?>
			<div class="gt-tour-card__spots <?= $remaining <= 3 ? 'gt-spots--critical' : ( $remaining <= 7 ? 'gt-spots--low' : '' ) ?>">
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
				<?= $remaining === 0 ? 'Fully booked' : '<strong>' . $remaining . '</strong> spot' . ($remaining !== 1 ? 's' : '') . ' remaining' ?>
			</div>
			<?php endif; ?>
            <h3 class="gt-tour-card__title"><?= esc_html( get_the_title( $id ) ) ?></h3>
            <div class="gt-tour-card__meta">
                <?php foreach ( ['departs' => 'Departs', 'duration' => 'Duration', 'group_size' => 'Group'] as $key => $label ) : ?>
                    <?php if ( $meta( $key ) ) : ?>
                    <div class="gt-tour-card__chip">
                        <span class="gt-tour-card__chip-lbl"><?= $label ?></span>
                        <span class="gt-tour-card__chip-val"><?= esc_html( $meta( $key ) ) ?></span>
                    </div>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
            <?php if ( $price ) : ?>
            <div class="gt-tour-card__price-row">
                <span class="gt-tour-card__from">from</span>
                <span class="gt-tour-card__price">$<?= esc_html( number_format( (float) $price ) ) ?></span>
                <span class="gt-tour-card__pp">/ person</span>
            </div>
            <?php endif; ?>
            <button class="gt-tour-card__btn" data-tour-id="<?= $id ?>">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M5 12h14M12 5l7 7-7 7"/></svg>
                View Tour
            </button>
        </div>
    </div>
    <?php
    return ob_get_clean();
}
   
add_shortcode( 'group_tours', function ( $atts ) {
    $atts = shortcode_atts( [
        'count'    => -1,
        'featured' => '',
        'ids'      => '',
        'per_page' => 6,
    ], $atts );

    $args = [
        'post_type'      => 'group_tour',
        'post_status'    => 'publish',
        'posts_per_page' => intval( $atts['per_page'] ),
        'paged'          => 1,
    ];

    if ( ! empty( $atts['ids'] ) ) {
        $ids = array_filter( array_map( 'intval', explode( ',', $atts['ids'] ) ) );
        $args['post__in']       = $ids;
        $args['orderby']        = 'post__in';
        $args['posts_per_page'] = count( $ids );
    }

    if ( $atts['featured'] === 'yes' ) {
        $args['meta_query'] = [ [ 'key' => '_gt_featured', 'value' => '1' ] ];
    }

    $query = new WP_Query( $args );
    if ( ! $query->have_posts() ) return '<p>No tours found.</p>';

    // Pass config to JS via data attributes
    $has_more   = $query->max_num_pages > 1;
    $total_pages = $query->max_num_pages;

    ob_start();
    ?>
    <div class="gt-tours-wrapper"
         data-per-page="<?= esc_attr( $atts['per_page'] ) ?>"
         data-featured="<?= esc_attr( $atts['featured'] ) ?>"
         data-ids="<?= esc_attr( $atts['ids'] ) ?>"
         data-total-pages="<?= esc_attr( $total_pages ) ?>"
         data-current-page="1">

        <div class="gt-tours-grid" id="gt-tours-grid-<?= uniqid() ?>">
            <?php while ( $query->have_posts() ) : $query->the_post();
                echo gt_render_card( get_the_ID() );
            endwhile; ?>
        </div>

        <?php if ( $has_more ) : ?>
        <div class="gt-load-more-wrap">
            <button class="gt-load-more-btn">
                <span class="gt-load-more-label">Load More Tours</span>
                <span class="gt-load-more-spinner" style="display:none;"></span>
            </button>
            <p class="gt-load-more-count"></p>
        </div>
        <?php endif; ?>

    </div>
    <?php
    wp_reset_postdata();
    return ob_get_clean();
} );

/* ============================================================
   6. META BOXES
   ============================================================ */
add_action( 'add_meta_boxes', function () {
    add_meta_box( 'gt_details',    'Tour Details', 'gt_render_details_box',    'group_tour', 'normal', 'high' );
    add_meta_box( 'gt_itinerary',  'Itinerary',    'gt_render_itinerary_box',  'group_tour', 'normal', 'high' );
    add_meta_box( 'gt_highlights', 'Highlights',   'gt_render_highlights_box', 'group_tour', 'normal', 'high' );
    add_meta_box( 'gt_includes',   'Includes',     'gt_render_includes_box',   'group_tour', 'normal', 'high' );
} );

add_action( 'admin_head', function () {
    $screen = get_current_screen();
    if ( ! $screen || $screen->post_type !== 'group_tour' ) return;
    echo '<style>
        .gt-meta-grid   { display:grid; grid-template-columns:1fr 1fr 1fr; gap:16px; margin-bottom:16px; }
        .gt-meta-grid-2 { display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:16px; }
        .gt-meta-field label { display:block; font-weight:600; font-size:12px; text-transform:uppercase; letter-spacing:1px; color:#555; margin-bottom:6px; }
        .gt-meta-field input, .gt-meta-field textarea, .gt-meta-field select { width:100%; padding:8px 10px; border:1px solid #ddd; border-radius:6px; font-size:14px; }
        .gt-meta-field input:focus, .gt-meta-field textarea:focus { border-color:#00C4CC; outline:none; box-shadow:0 0 0 2px rgba(0,196,204,0.15); }
        .gt-section-label { font-size:13px; font-weight:700; text-transform:uppercase; letter-spacing:1px; color:#336DBF; margin:20px 0 12px; border-bottom:2px solid #00C4CC; padding-bottom:6px; }
        .gt-repeat-row { display:grid; gap:12px; background:#f9f9f9; border:1px solid #eee; border-radius:8px; padding:14px; margin-bottom:10px; position:relative; }
        .gt-repeat-row .gt-remove-row { position:absolute; top:10px; right:10px; background:#e74c3c; color:#fff; border:none; border-radius:4px; padding:3px 10px; font-size:12px; cursor:pointer; }
        .gt-add-row-btn { background:#00C4CC; color:#fff; border:none; border-radius:6px; padding:8px 18px; font-size:13px; font-weight:600; cursor:pointer; margin-top:4px; }
        .gt-add-row-btn:hover { background:#009fa6; }
        .gt-itin-grid      { grid-template-columns:100px 1fr 1fr; }
        .gt-highlight-grid { grid-template-columns:60px 1fr 2fr; }
        .gt-inc-grid       { grid-template-columns:80px 1fr; }
    </style>';
} );

function gt_render_details_box( $post ) {
    wp_nonce_field( 'gt_save_meta', 'gt_nonce' );
    $f = fn( $key ) => esc_attr( get_post_meta( $post->ID, '_gt_' . $key, true ) );
    ?>
    <div class="gt-section-label">Basic Info</div>
    <div class="gt-meta-grid">
        <div class="gt-meta-field"><label>Destination Line</label><input type="text" name="gt_destination" value="<?= $f('destination') ?>" placeholder="Kenya · Tanzania · 9 Days"></div>
        <div class="gt-meta-field"><label>Departs</label><input type="text" name="gt_departs" value="<?= $f('departs') ?>" placeholder="Aug 12"></div>
        <div class="gt-meta-field"><label>Duration</label><input type="text" name="gt_duration" value="<?= $f('duration') ?>" placeholder="9 Days"></div>
    </div>
    <div class="gt-meta-grid">
        <div class="gt-meta-field"><label>Group Size</label><input type="text" name="gt_group_size" value="<?= $f('group_size') ?>" placeholder="Max 12"></div>
        <div class="gt-meta-field"><label>Price (per person)</label><input type="text" name="gt_price" value="<?= $f('price') ?>" placeholder="4850"></div>
        <div class="gt-meta-field"><label>Featured Departure?</label>
            <select name="gt_featured">
                <option value="0" <?= selected( $f('featured'), '0', false ) ?>>No</option>
                <option value="1" <?= selected( $f('featured'), '1', false ) ?>>Yes</option>
            </select>
        </div>
    </div>
    <div class="gt-meta-grid-2">
        <div class="gt-meta-field"><label>Reserve Button Label</label><input type="text" name="gt_btn_label" value="<?= $f('btn_label') ?>" placeholder="Reserve My Spot"></div>
    </div>
	<div class="gt-section-label">Booking Deadline</div>
    <div class="gt-meta-grid-2">
      <div class="gt-meta-field">
        <label>Booking Deadline Date</label>
        <input type="date" name="gt_deadline" value="<?= $f('deadline') ?>">
        <p style="font-size:12px;color:#888;margin-top:4px;">Tour will be hidden automatically after this date. Leave blank to always show.</p>
     </div>
     <div class="gt-meta-field">
        <label>Deadline Label (shown on card)</label>
        <input type="text" name="gt_deadline_label" value="<?= $f('deadline_label') ?>" placeholder="Book by Aug 1">
     </div>
    </div>
	<div class="gt-section-label">Availability</div>
<div class="gt-meta-grid-2">
    <div class="gt-meta-field">
        <label>Total Spots</label>
        <input type="number" name="gt_spots_total" value="<?= $f('spots_total') ?>" placeholder="12" min="0">
    </div>
    <div class="gt-meta-field">
        <label>Spots Taken</label>
        <input type="number" name="gt_spots_taken" value="<?= $f('spots_taken') ?>" placeholder="0" min="0">
        <p style="font-size:12px;color:#888;margin-top:4px;">Frontend will show: <strong><?= max(0, intval($f('spots_total')) - intval($f('spots_taken'))) ?></strong> spots remaining.</p>
    </div>
</div>
    <?php
}

function gt_render_itinerary_box( $post ) {
    $rows = get_post_meta( $post->ID, '_gt_itinerary', true ) ?: [];
    echo '<div id="gt-itinerary-rows">';
    foreach ( $rows as $i => $row ) : ?>
        <div class="gt-repeat-row gt-itin-grid">
            <button type="button" class="gt-remove-row" onclick="this.closest('.gt-repeat-row').remove()">✕ Remove</button>
            <div class="gt-meta-field"><label>Day Label</label><input type="text" name="gt_itinerary[<?= $i ?>][day]" value="<?= esc_attr($row['day'] ?? '') ?>" placeholder="D1"></div>
            <div class="gt-meta-field"><label>Sub-label</label><input type="text" name="gt_itinerary[<?= $i ?>][sublabel]" value="<?= esc_attr($row['sublabel'] ?? '') ?>" placeholder="Arrival Day"></div>
            <div class="gt-meta-field"><label>Title</label><input type="text" name="gt_itinerary[<?= $i ?>][title]" value="<?= esc_attr($row['title'] ?? '') ?>" placeholder="Title"></div>
            <div class="gt-meta-field" style="grid-column:2/-1"><label>Description</label><textarea name="gt_itinerary[<?= $i ?>][desc]" rows="2"><?= esc_textarea($row['desc'] ?? '') ?></textarea></div>
        </div>
    <?php endforeach;
    echo '</div>';
    echo '<button type="button" class="gt-add-row-btn" onclick="gtAddRow(\'itinerary\')">+ Add Day</button>';
}

function gt_render_highlights_box( $post ) {
    $rows = get_post_meta( $post->ID, '_gt_highlights', true ) ?: [];
    echo '<div id="gt-highlights-rows">';
    foreach ( $rows as $i => $row ) : ?>
        <div class="gt-repeat-row" style="grid-template-columns:1fr 2fr;">
            <button type="button" class="gt-remove-row" onclick="this.closest('.gt-repeat-row').remove()">✕</button>
            <div class="gt-meta-field">
                <label>Title</label>
                <input type="text" name="gt_highlights[<?= $i ?>][title]" value="<?= esc_attr($row['title'] ?? '') ?>" placeholder="Big Five Sightings">
            </div>
            <div class="gt-meta-field">
                <label>Description</label>
                <input type="text" name="gt_highlights[<?= $i ?>][desc]" value="<?= esc_attr($row['desc'] ?? '') ?>" placeholder="Expert guides with 95% success rate.">
            </div>
        </div>
    <?php endforeach;
    echo '</div>';
    echo '<button type="button" class="gt-add-row-btn" onclick="gtAddRow(\'highlights\')">+ Add Highlight</button>';
}

function gt_render_includes_box( $post ) {
    $rows = get_post_meta( $post->ID, '_gt_includes', true ) ?: [];
    echo '<div id="gt-includes-rows">';
    foreach ( $rows as $i => $row ) : ?>
        <div class="gt-repeat-row gt-inc-grid">
            <button type="button" class="gt-remove-row" onclick="this.closest('.gt-repeat-row').remove()">✕</button>
            <div class="gt-meta-field"><label>Type</label>
                <select name="gt_includes[<?= $i ?>][type]">
                    <option value="included" <?= selected($row['type'] ?? '', 'included', false) ?>>✓ Included</option>
                    <option value="excluded" <?= selected($row['type'] ?? '', 'excluded', false) ?>>✕ Excluded</option>
                </select>
            </div>
            <div class="gt-meta-field"><label>Item</label><input type="text" name="gt_includes[<?= $i ?>][item]" value="<?= esc_attr($row['item'] ?? '') ?>" placeholder="All inter-destination flights & transfers"></div>
        </div>
    <?php endforeach;
    echo '</div>';
    echo '<button type="button" class="gt-add-row-btn" onclick="gtAddRow(\'includes\')">+ Add Item</button>';
}

add_action( 'admin_footer', function () {
    $screen = get_current_screen();
    if ( ! $screen || $screen->post_type !== 'group_tour' ) return;
    $ic = count( (array) get_post_meta( get_the_ID(), '_gt_itinerary',  true ) );
    $hc = count( (array) get_post_meta( get_the_ID(), '_gt_highlights', true ) );
    $nc = count( (array) get_post_meta( get_the_ID(), '_gt_includes',   true ) );
    ?>
    <script>
    var gtRowCounts = { itinerary: <?= $ic ?>, highlights: <?= $hc ?>, includes: <?= $nc ?> };
    function gtAddRow(type) {
        var i = gtRowCounts[type]++;
        var html = '';
        if (type === 'itinerary') {
            html = '<div class="gt-repeat-row gt-itin-grid"><button type="button" class="gt-remove-row" onclick="this.closest(\'.gt-repeat-row\').remove()">✕ Remove</button>'
                 + '<div class="gt-meta-field"><label>Day Label</label><input type="text" name="gt_itinerary['+i+'][day]" placeholder="D1"></div>'
                 + '<div class="gt-meta-field"><label>Sub-label</label><input type="text" name="gt_itinerary['+i+'][sublabel]" placeholder="Arrival Day"></div>'
                 + '<div class="gt-meta-field"><label>Title</label><input type="text" name="gt_itinerary['+i+'][title]" placeholder="Title"></div>'
                 + '<div class="gt-meta-field" style="grid-column:2/-1"><label>Description</label><textarea name="gt_itinerary['+i+'][desc]" rows="2"></textarea></div></div>';
            document.getElementById('gt-itinerary-rows').insertAdjacentHTML('beforeend', html);
		} else if (type === 'highlights') {
			html = '<div class="gt-repeat-row" style="grid-template-columns:1fr 2fr;"><button type="button" class="gt-remove-row" onclick="this.closest(\'.gt-repeat-row\').remove()">✕</button>'
				 + '<div class="gt-meta-field"><label>Title</label><input type="text" name="gt_highlights['+i+'][title]" placeholder="Big Five Sightings"></div>'
				 + '<div class="gt-meta-field"><label>Description</label><input type="text" name="gt_highlights['+i+'][desc]" placeholder="Description"></div></div>';
			document.getElementById('gt-highlights-rows').insertAdjacentHTML('beforeend', html);
        } else if (type === 'includes') {
            html = '<div class="gt-repeat-row gt-inc-grid"><button type="button" class="gt-remove-row" onclick="this.closest(\'.gt-repeat-row\').remove()">✕</button>'
                 + '<div class="gt-meta-field"><label>Type</label><select name="gt_includes['+i+'][type]"><option value="included">✓ Included</option><option value="excluded">✕ Excluded</option></select></div>'
                 + '<div class="gt-meta-field"><label>Item</label><input type="text" name="gt_includes['+i+'][item]" placeholder="Item description"></div></div>';
            document.getElementById('gt-includes-rows').insertAdjacentHTML('beforeend', html);
        }
    }
    </script>
    <?php
} );

/* ============================================================
   7. SAVE META
   ============================================================ */
add_action( 'save_post_group_tour', function ( $post_id ) {
    if ( ! isset( $_POST['gt_nonce'] ) || ! wp_verify_nonce( $_POST['gt_nonce'], 'gt_save_meta' ) ) return;
    if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
    if ( ! current_user_can( 'edit_post', $post_id ) ) return;

    foreach ( [ 'destination', 'departs', 'duration', 'group_size', 'price', 'featured', 'btn_label', 'deadline', 'deadline_label', 'spots_total', 'spots_taken' ] as $key ) {
        if ( isset( $_POST[ 'gt_' . $key ] ) ) {
            update_post_meta( $post_id, '_gt_' . $key, sanitize_text_field( $_POST[ 'gt_' . $key ] ) );
        }
    }

    foreach ( [ 'itinerary' => 'title', 'highlights' => 'title', 'includes' => 'item' ] as $group => $required_field ) {
        if ( isset( $_POST[ 'gt_' . $group ] ) && is_array( $_POST[ 'gt_' . $group ] ) ) {
            $rows = [];
            foreach ( $_POST[ 'gt_' . $group ] as $row ) {
                if ( empty( $row[ $required_field ] ) ) continue;
                $clean = [];
                foreach ( $row as $k => $v ) {
                    $clean[ $k ] = $k === 'desc' ? sanitize_textarea_field( $v ) : sanitize_text_field( $v );
                }
                $rows[] = $clean;
            }
            update_post_meta( $post_id, '_gt_' . $group, $rows );
        } else {
            update_post_meta( $post_id, '_gt_' . $group, [] );
        }
    }
} );


/* ============================================================
   8. Deadline Filter on Tours
   ============================================================ */
add_action( 'pre_get_posts', function ( $query ) {
    if ( ! isset( $query->query['post_type'] ) || $query->query['post_type'] !== 'group_tour' ) return;
    if ( is_admin() ) return; // Always show all tours in the admin

    $today = date( 'Y-m-d' );

    // Exclude tours where deadline is set AND has passed
    $existing = $query->get( 'meta_query' ) ?: [];
    $query->set( 'meta_query', array_merge( $existing, [
        'relation' => 'AND',
        [
            'relation' => 'OR',
            // No deadline set at all
            [
                'key'     => '_gt_deadline',
                'compare' => 'NOT EXISTS',
            ],
            // Deadline is empty string
            [
                'key'     => '_gt_deadline',
                'value'   => '',
                'compare' => '=',
            ],
            // Deadline is today or in the future
            [
                'key'     => '_gt_deadline',
                'value'   => $today,
                'compare' => '>=',
                'type'    => 'DATE',
            ],
        ],
    ] ) );
} );


/* ============================================================
   8. ADMIN COLUMNS
   ============================================================ */
add_filter( 'manage_group_tour_posts_columns', function ( $cols ) {
    return array_merge(
        array_slice( $cols, 0, 2 ),
        [ 'gt_dest' => 'Destination', 'gt_departs' => 'Departs', 'gt_price' => 'Price', 'gt_deadline' => 'Deadline', 'gt_featured' => 'Featured' ],
        array_slice( $cols, 2 )
    );
} );

add_action( 'manage_group_tour_posts_custom_column', function ( $col, $post_id ) {
    $m = fn( $k ) => get_post_meta( $post_id, '_gt_' . $k, true );
    switch ( $col ) {
        case 'gt_dest':     echo esc_html( $m('destination') ); break;
        case 'gt_departs':  echo esc_html( $m('departs') ); break;
        case 'gt_price':    echo $m('price') ? '$' . number_format( (float) $m('price') ) : '—'; break;
        case 'gt_featured': echo $m('featured') === '1' ? '<span style="color:#aaed2b;font-weight:700;">★ Yes</span>' : '—'; break;
        case 'gt_deadline':
            $d = $m('deadline');
            if ( ! $d ) { echo '—'; break; }
            $days  = (int) ceil( ( strtotime($d) - time() ) / 86400 );
            $color = $days <= 0 ? '#e74c3c' : ( $days <= 7 ? '#f39c12' : '#2ecc71' );
            printf( '<span style="color:%s;font-weight:600;">%s</span><br><span style="font-size:11px;color:#999;">%s</span>',
                $color,
                esc_html( date('M j, Y', strtotime($d)) ),
                $days <= 0 ? 'Expired' : $days . ' days left'
            );
            break;
    }
}, 10, 2 );
