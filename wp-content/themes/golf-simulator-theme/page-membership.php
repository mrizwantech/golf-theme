<?php
/**
 * Template Name: Membership Page
 */
get_header();
$selected_package = isset($_GET['package']) ? strtoupper(sanitize_text_field(wp_unslash($_GET['package']))) : '';
?>
<main class="membership-page-shell">
    <section class="section">
        <div class="container">
            <?php if ($selected_package) : ?>
                <?php echo golf_simulator_theme_render_membership_signup($selected_package); ?>
            <?php else : ?>
            <div class="section-heading section-heading-center">
                <h1 class="kicker">Membership</h1>
                <h3 class="section-title">Memberships Opening Soon</h3>
                <p>We are confirming our opening date. Choose a plan to sign up for an alert, and we will let you know as soon as membership enrollment opens.</p>
            </div>

            <?php echo do_shortcode('[golf_simulator_membership_packages]'); ?>
            <?php endif; ?>
        </div>
    </section>
</main>
<?php get_footer(); ?>
