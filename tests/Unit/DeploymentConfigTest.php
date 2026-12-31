<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class DeploymentConfigTest extends TestCase
{
    public function test_clothing_qa_snapshots_are_kept_out_of_the_public_directory(): void
    {
        $this->assertDirectoryDoesNotExist(dirname(__DIR__, 2).'/public/local-clothing-qa');
    }

    public function test_instagram_post_migrations_are_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $migrations = preg_split('/\s+/', trim($match[1] ?? ''));
        $this->assertContains('database/migrations/2026_12_24_120000_create_instagram_weekly_wraps.php', $migrations);
        $this->assertContains('database/migrations/2026_12_29_140000_create_instagram_monthly_movers_posts.php', $migrations);
        $this->assertContains('database/migrations/2026_12_29_150000_create_instagram_friday_entries_posts.php', $migrations);
        $this->assertContains('database/migrations/2026_12_29_160000_create_instagram_event_wraps.php', $migrations);
    }

    public function test_event_calendar_region_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $migrations = preg_split('/\s+/', trim($match[1] ?? ''));
        $this->assertContains('database/migrations/2026_12_15_120000_add_calendar_region_to_events.php', $migrations);
        $this->assertContains('database/migrations/2026_12_15_130000_create_calendar_regions.php', $migrations);
    }

    public function test_undated_event_draft_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_12_14_130000_allow_undated_event_drafts.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }
    public function test_series_coordinator_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_12_14_120000_add_series_coordinators.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }
    public function test_clothing_supplier_costs_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_12_07_170000_create_clothing_supplier_costs.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }
    public function test_director_clothing_allocation_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_12_07_140000_create_director_payment_clothing_allocations.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }
    public function test_payfast_onsite_attempt_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_12_07_120000_create_payfast_onsite_attempts_table.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }
    public function test_event_position_rankings_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_12_06_150000_create_event_position_rankings.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }
    public function test_private_walkover_reason_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_12_06_120000_add_private_walkover_reasons.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }
    public function test_player_rating_archive_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_12_05_190000_create_player_rating_archive.php', preg_split('/\s+/', trim($match[1] ?? '')));
        $this->assertContains('database/migrations/2026_12_05_200000_enrich_player_rating_archive.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }
    public function test_super_user_plus_test_checkout_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_12_03_180000_add_super_user_test_to_player_plus_orders.php', preg_split('/\s+/', trim($match[1] ?? '')));
        $this->assertContains('database/migrations/2026_12_03_190000_add_test_authorizer_to_player_plus_orders.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }

    public function test_player_family_access_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_12_03_120000_create_player_family_access.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }

    public function test_round_robin_void_marker_migration_is_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_27_160000_add_round_robin_void_marker_to_fixtures.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }

    public function test_playoff_scoring_migration_is_explicitly_allowlisted(): void
    {
        $config=(string)file_get_contents(dirname(__DIR__,2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms',$config,$match);
        $this->assertContains('database/migrations/2026_11_27_140000_add_playoff_score_format_to_draw_settings.php',preg_split('/\s+/',trim($match[1]??'')));
    }

    public function test_category_cancellation_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_26_090000_add_category_cancellation.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }

    public function test_event_rich_content_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_24_120000_expand_event_rich_content.php', preg_split('/\\s+/', trim($match[1] ?? '')));
    }

    public function test_pathway_level_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_23_150000_add_pathway_levels_to_events_and_categories.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }

    public function test_player_history_projection_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_23_140000_create_player_history_projections.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }

    public function test_ctr_planner_migrations_are_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $paths = preg_split('/\s+/', trim($match[1] ?? ''));
        $this->assertContains('database/migrations/2026_11_23_120000_create_ctr_event_planner.php', $paths);
        $this->assertContains('database/migrations/2026_11_23_121000_make_ctr_draw_groups_transactional.php', $paths);
    }
    public function test_event_updates_migration_is_allowlisted(): void
    {
        $config = file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        $this->assertStringContainsString('database/migrations/2026_11_20_200000_create_plus_event_updates.php', $config);
    }

    public function test_plus_digest_preferences_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_20_180000_create_plus_digest_preferences.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }

    public function test_camp_workflow_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_20_160000_create_camp_workflows.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }
    public function test_practice_camp_plan_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_20_120000_create_practice_camp_plans.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }

    public function test_individual_provider_refund_attempt_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_19_160000_create_individual_provider_refund_attempts.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }
    public function test_host_court_plan_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_19_180000_add_court_plan_to_host_event_applications.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }

    public function test_host_application_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_19_170000_create_host_event_applications.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }

    public function test_marketing_portal_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_19_150000_create_marketing_portal_tables.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }

    public function test_nomination_archive_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_19_130000_add_archive_to_event_nominations.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }
    public function test_individual_beneficiary_correction_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_19_120000_create_individual_beneficiary_corrections.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }

    public function test_loser_feeder_slot_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_14_100000_add_loser_feeder_slot_to_fixtures.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }
    public function test_plus_publication_notification_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_03_150000_create_plus_publication_notifications.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }
    public function test_event_payout_correction_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_02_220000_add_event_payout_corrections.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }

    public function test_director_net_settlement_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_02_170000_add_director_net_settlement_links.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }

    public function test_capester_support_queue_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_02_150000_create_capester_support_requests.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }
    public function test_player_plus_access_override_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_02_120000_create_player_plus_access_overrides.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }

    public function test_player_plus_monthly_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_01_180000_add_player_plus_monthly_subscriptions.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }

    public function test_teamsheet_profile_link_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $this->assertContains('database/migrations/2026_11_01_180000_create_teamsheet_profile_link_requests.php', preg_split('/\s+/', trim($match[1] ?? '')));
    }

    public function test_teamsheet_tennis_import_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $paths = preg_split('/\s+/', trim($match[1] ?? ''));
        $this->assertContains('database/migrations/2026_11_01_170000_create_teamsheet_tennis_imports.php', $paths);
    }

    public function test_player_pathway_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $paths = preg_split('/\s+/', trim($match[1] ?? ''));
        $this->assertContains('database/migrations/2026_11_01_160000_create_player_pathway_tables.php', $paths);
    }

    public function test_player_plus_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $paths = preg_split('/\s+/', trim($match[1] ?? ''));
        $this->assertContains('database/migrations/2026_11_01_140000_create_player_plus_memberships.php', $paths);
    }

    public function test_event_assistant_migrations_are_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $paths = preg_split('/\s+/', trim($match[1] ?? ''));
        $this->assertContains('database/migrations/2026_11_01_120000_create_event_assistant_tables.php', $paths);
        $this->assertContains('database/migrations/2026_11_01_120100_create_event_assistant_timing_observations.php', $paths);
    }

    public function test_two_stage_round_robin_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $paths = preg_split('/\s+/', trim($match[1] ?? ''));
        $this->assertContains('database/migrations/2026_10_30_140000_add_round_robin_phases_to_draw_groups.php', $paths);
    }

    public function test_timed_match_settings_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $paths = preg_split('/\\s+/', trim($match[1] ?? ''));
        $this->assertContains('database/migrations/2026_10_29_120000_add_timed_match_settings_to_draw_settings.php', $paths);
    }

    public function test_category_adjustment_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $paths = preg_split('/\s+/', trim($match[1] ?? ''));
        $this->assertContains('database/migrations/2026_10_27_120000_create_category_adjustments.php', $paths);
    }

    public function test_regional_clothing_settlement_migration_is_explicitly_allowlisted(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.config');
        preg_match('/^MIGRATION_PATHS="([^"]*)"/ms', $config, $match);
        $paths = preg_split('/\s+/', trim($match[1] ?? ''));
        $this->assertContains('database/migrations/2026_10_21_210000_create_regional_clothing_settlements.php', $paths);
        $this->assertContains('database/migrations/2026_10_22_010000_create_clothing_refund_historical_imports.php', $paths);
        $this->assertContains('database/migrations/2026_10_22_020000_create_event_region_financial_recipient_links.php', $paths);
    }

    public function test_optional_public_assets_do_not_make_sync_return_failure(): void
    {
        $script = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2).'/deploy.sh'));

        $this->assertStringContainsString('run_php "$APP_PATH/scripts/deployment-assets.php" "$APP_PATH/public" "$PUBLIC_HTML" "$SYNC_FOLDERS" "$SYNC_ROOT_FILES"', $script);
        $this->assertStringNotContainsString('[ -f "$APP_PATH/public/$file" ] && cp', $script);
    }

    public function test_deployment_leaves_blade_compilation_to_requests(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.sh');

        $this->assertStringNotContainsString('cache_views_with_progress', $script);
        $this->assertStringNotContainsString('view:cache', $script);
        $this->assertStringNotContainsString('deployment:cache-views', $script);
        $this->assertStringContainsString('sync_public_html; run_php "$APP_PATH/artisan" queue:restart', $script);
    }

    public function test_live_deployment_never_clears_the_canonical_route_cache(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.sh');

        $this->assertStringContainsString("if [ \"\$LIVE_DEPLOY\" = true ]; then\n    run_php \"\$APP_PATH/artisan\" optimize:clear --except=routes,views\nelse\n    run_php \"\$APP_PATH/artisan\" optimize:clear\nfi", str_replace("\r\n", "\n", $script));
        $this->assertStringContainsString("if [ \"\$LIVE_DEPLOY\" = true ]; then\n    run_php \"\$APP_PATH/scripts/deployment-route-cache.php\" \"\$APP_PATH\"\nelse\n    run_php \"\$APP_PATH/artisan\" route:cache\nfi", str_replace("\r\n", "\n", $script));
    }

    public function test_live_route_cache_build_keeps_old_cache_readable_until_publication(): void
    {
        $result = $this->runRouteCacheBuild('success');

        $this->assertSame(0, $result['exitCode'], $result['stderr']);
        $this->assertSame('<?php return "new routes";', $result['cache']);
        $this->assertSame("old routes\nold routes\n", $result['observed']);
        $this->assertSame([], $result['staged']);
    }

    public function test_live_route_cache_uses_custom_environment_cache_path(): void
    {
        $result = $this->runRouteCacheBuild('success', true);

        $this->assertSame(0, $result['exitCode'], $result['stderr']);
        $this->assertSame('<?php return "new routes";', $result['cache']);
        $this->assertSame("old routes\nold routes\n", $result['observed']);
        $this->assertSame([], $result['staged']);
    }

    public function test_live_route_cache_preserves_old_cache_and_cleans_up_failed_builds(): void
    {
        foreach (['failure', 'empty', 'malformed'] as $mode) {
            $result = $this->runRouteCacheBuild($mode);

            $this->assertSame(1, $result['exitCode'], $mode.': '.$result['stderr']);
            $this->assertSame('old routes', $result['cache'], $mode);
            $this->assertSame([], $result['staged'], $mode);
        }
    }

    public function test_live_route_cache_builds_current_routes_using_real_laravel_command(): void
    {
        $result = $this->runRouteCacheBuild('framework');

        $this->assertSame(0, $result['exitCode'], $result['stderr']);
        $this->assertStringContainsString('deployment-fixture-current', $result['cache']);
        $this->assertSame("old routes\nold routes\n", $result['observed']);
        $this->assertSame([], $result['staged']);
    }

    public function test_live_route_cache_honors_external_custom_path_with_cached_config(): void
    {
        $result = $this->runRouteCacheBuild('success', true, true);

        $this->assertSame(0, $result['exitCode'], $result['stderr']);
        $this->assertSame('<?php return "new routes";', $result['cache']);
        $this->assertSame("old routes\nold routes\n", $result['observed']);
        $this->assertSame([], $result['staged']);
    }

    /** @return array{exitCode: int, stderr: string, cache: string, observed: string, staged: array} */
    private function runRouteCacheBuild(string $mode, bool $customPath = false, bool $cachedConfig = false): array
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ct-route-deploy-'.bin2hex(random_bytes(8));
        mkdir($root.'/vendor', 0777, true);
        mkdir($root.'/bootstrap/cache', 0777, true);
        $cache = $root.'/bootstrap/cache/'.($customPath ? 'custom.php' : 'routes-v7.php');
        file_put_contents($cache, 'old routes');
        file_put_contents($root.'/.env', $customPath ? "APP_ROUTES_CACHE=bootstrap/cache/custom.php\n" : '');
        file_put_contents($root.'/vendor/autoload.php', '<?php require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).';');
        mkdir($root.'/storage/framework/views', 0777, true);
        file_put_contents($root.'/bootstrap/providers.php', '<?php return [];');
        if ($cachedConfig) {
            file_put_contents($root.'/bootstrap/cache/config.php', '<?php return [];');
        }
        file_put_contents($root.'/routes.php', '<?php Illuminate\\Support\\Facades\\Route::get("/deployment-fixture-current", fn () => "current")->name("deployment-fixture-current");');
        file_put_contents($root.'/bootstrap/app.php', '<?php $app = Illuminate\\Foundation\\Application::configure(basePath: dirname(__DIR__))->withRouting(web: dirname(__DIR__)."/routes.php")->create(); if (PHP_OS_FAMILY === "Windows") { $app->addAbsoluteCachePathPrefix(substr(__DIR__, 0, 2)); } return $app;');
        file_put_contents($root.'/artisan', <<<'PHP'
<?php
require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
(new Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables)->bootstrap($app);
$staged = $app->getCachedRoutesPath();
$canonical = getenv('CT_FIXTURE_CANONICAL');
if ($staged === $canonical || ! str_starts_with(basename($staged), '.routes-deploy-')) {
    fwrite(STDERR, 'Unexpected route build path: '.$staged."\n");
    exit(9);
}
file_put_contents(__DIR__.'/observed', file_get_contents($canonical)."\n", FILE_APPEND);
if (getenv('CT_FIXTURE_BUILD') === 'framework') {
    $status = $app->handleCommand(new Symfony\Component\Console\Input\ArgvInput);
    file_put_contents(__DIR__.'/observed', file_get_contents($canonical)."\n", FILE_APPEND);
    exit($status);
}
// Model route:cache's route:clear, then its write of the freshly compiled routes.
if (is_file($staged)) {
    unlink($staged);
}
$mode = getenv('CT_FIXTURE_BUILD');
file_put_contents($staged, match ($mode) {
    'empty' => '',
    'malformed' => '<?php syntax invalid !!!',
    default => '<?php return "new routes";',
});
file_put_contents(__DIR__.'/observed', file_get_contents($canonical)."\n", FILE_APPEND);
exit($mode === 'failure' ? 1 : 0);
PHP);
        $environment = getenv();
        unset($environment['APP_ROUTES_CACHE'], $environment['APP_CONFIG_CACHE']);
        if ($cachedConfig) {
            $environment['APP_ROUTES_CACHE'] = $cache;
        }
        $environment['CT_FIXTURE_CANONICAL'] = $cache;
        $environment['CT_FIXTURE_BUILD'] = $mode;
        try {
            $process = proc_open(
                [PHP_BINARY, dirname(__DIR__, 2).'/scripts/deployment-route-cache.php', $root],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                $environment
            );
            $this->assertIsResource($process);
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            if ($exitCode !== 0) {
                $stderr .= $stdout;
            }
            $observed = is_file($root.'/observed') ? (string) file_get_contents($root.'/observed') : '';
            $staged = glob($root.'/bootstrap/cache/.routes-deploy-*');
            $cache = (string) file_get_contents($cache);

            return compact('exitCode', 'stderr', 'cache', 'observed', 'staged');
        } finally {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($root);
        }
    }

    public function test_fast_ci_quality_gate_checks_deployment_configuration_after_dependencies(): void
    {
        $workflow = (string) file_get_contents(dirname(__DIR__, 2).'/.github/workflows/ci.yml');
        $this->assertSame(1, preg_match('/^  quality:\r?\n(.*?)(?=^  [a-zA-Z0-9_-]+:|\z)/ms', $workflow, $matches));
        $quality = $matches[1];
        $command = 'php vendor/bin/phpunit tests/Unit/DeploymentConfigTest.php --fail-on-skipped';
        $dependencies = strpos($quality, 'composer install --no-interaction');
        $check = strpos($quality, $command);

        $this->assertNotFalse($dependencies);
        $this->assertNotFalse($check);
        $this->assertLessThan($check, $dependencies, 'Deployment checks must run after dependencies are installed.');
    }

    public function test_readable_approval_uses_exact_preflight_and_preserves_incident_repair_gate(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.sh');

        $this->assertStringContainsString('--approved-migrations)', $script);
        $this->assertStringContainsString('--approved-migrations=*)', $script);
        $this->assertStringContainsString('Supply migration approval only once', $script);
        $this->assertStringContainsString('printf \'%s\' "$2" | base64', $script);
        $this->assertStringContainsString('[ "$PLAIN_MIGRATION_APPROVAL" = true ] && grep -Fxq', $script);
        $this->assertStringContainsString('deploy-ct main --expected-sha %s --approved-migrations %s', $script);
    }

    public function test_predictable_checkout_and_dependency_failures_precede_migration_approval(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2).'/deploy.sh');
        $prompt = strpos($script, 'Type DEPLOY');

        foreach (['merge-base --is-ancestor HEAD', 'Live deploy rejected:', 'Composer is unavailable;'] as $check) {
            $position = strpos($script, $check);
            $this->assertNotFalse($position);
            $this->assertLessThan($prompt, $position);
        }
    }

    public function test_release_allowlists_every_new_migration_after_the_reviewed_baseline(): void
    {
        $root = dirname(__DIR__, 2);
        $config = (string) file_get_contents($root.'/deploy.config');

        $this->assertSame(1, preg_match('/^MIGRATION_PATHS="([^"]*)"$/m', $config, $matches));

        $allowlistedMigrations = preg_split('/\s+/', trim($matches[1])) ?: [];
        $migrationFiles = glob($root.'/database/migrations/*.php') ?: [];
        $reviewedBaseline = '2026_09_27_000000';

        // Add only an exact, explicitly reviewed one-off migration here when it
        // must remain manual and must never be run by the normal deploy command.
        $manualOnlyMigrations = [];

        $requiredMigrations = array_values(array_filter(
            array_map(
                static fn (string $path): string => 'database/migrations/'.basename($path),
                $migrationFiles
            ),
            static fn (string $path): bool => basename($path) >= $reviewedBaseline
                && ! in_array($path, $manualOnlyMigrations, true)
        ));
        sort($requiredMigrations);

        $missingMigrations = array_values(array_diff($requiredMigrations, $allowlistedMigrations));

        $this->assertSame(
            [],
            $missingMigrations,
            'New migrations must be added to deploy.config or explicitly reviewed as manual-only: '.implode(', ', $missingMigrations)
        );
    }

    public function test_deploy_preflights_exact_target_migrations_before_downtime_or_merge(): void
    {
        $script = file_get_contents(dirname(__DIR__, 2).'/deploy.sh');

        $preflight = 'run_php "$PREFLIGHT_DIR/preflight.php"';
        $downtime = 'run_php "$APP_PATH/artisan" down --retry=60';
        $merge = 'git -C "$APP_PATH" merge --ff-only "$FETCHED_MAIN"';

        $this->assertStringContainsString('git -C "$APP_PATH" show "$FETCHED_MAIN:deploy.config"', $script);
        $this->assertStringContainsString('git -C "$APP_PATH" ls-tree -r --name-only "$FETCHED_MAIN"', $script);
        $this->assertStringContainsString('--approved-migrations-b64', $script);
        $this->assertLessThan(strpos($script, $downtime), strpos($script, $preflight));
        $this->assertLessThan(strpos($script, $merge), strpos($script, $preflight));
        $this->assertStringContainsString('done < "$PREFLIGHT_DIR/pending-migrations"', $script);
        $this->assertStringNotContainsString('for migration in $MIGRATION_PATHS', $script);
        $this->assertStringContainsString('diff --name-only HEAD.."$FETCHED_MAIN"', $script);
        $this->assertStringContainsString('[ "$REMOTE_HEAD" = "$FETCHED_MAIN" ] || fail', $script);
        $this->assertStringNotContainsString('HEAD..origin/main', $script);
        $this->assertStringNotContainsString('merge --ff-only "${EXPECTED_SHA:-origin/main}"', $script);
    }

    public function test_interactive_deploy_can_review_but_automation_still_requires_explicit_pending_approval(): void
    {
        $script = file_get_contents(dirname(__DIR__, 2).'/deploy.sh');

        $this->assertStringContainsString('[ -t 0 ] && [ -t 1 ] || fail \'Non-interactive deployments with pending migrations require --approved-migrations or --approved-migrations-b64\'', $script);
        $this->assertStringContainsString('Exact pending migrations for the target commit:', $script);
        $this->assertStringContainsString('Type DEPLOY to approve this exact migration set and continue:', $script);
        $this->assertStringContainsString('IFS= read -r INTERACTIVE_APPROVAL', $script);
        $this->assertStringContainsString('[ "$INTERACTIVE_APPROVAL" = DEPLOY ] || fail', $script);
        $this->assertStringContainsString("'Migration preflight failed: Pending migrations lack explicit per-run approval: '*", $script);
        $this->assertStringContainsString('Unable to determine an exact safe migration set', $script);
        $this->assertStringContainsString('--approved-migrations-b64', $script);
        $this->assertSame(3, substr_count($script, 'run_php "$PREFLIGHT_DIR/preflight.php"'));
        $this->assertStringContainsString('The pending Wilson Masters incident repair requires deliberate --approved-migrations-b64 input', $script);
    }

    public function test_maintenance_deployment_stays_offline_on_failure_and_syncs_assets_before_reopening(): void
    {
        $script = file_get_contents(dirname(__DIR__, 2).'/deploy.sh');
        $handler = substr($script, strpos($script, 'deployment_exit()'), strpos($script, 'sync_public_html()') - strpos($script, 'deployment_exit()'));

        $this->assertStringContainsString('trap deployment_exit EXIT', $script);
        $this->assertStringNotContainsString('artisan" up', $handler);
        $this->assertStringContainsString('mix-manifest.json', $script);
        $this->assertLessThan(strpos($script, 'sync_public_html; run_php'), strpos($script, 'composer install'));
        $this->assertLessThan(strpos($script, 'if [ "$LIVE_DEPLOY" = false ]; then run_php "$APP_PATH/artisan" up'), strpos($script, 'sync_public_html; run_php'));
    }

    public function test_deploy_does_not_execute_checkout_config_before_checkout_trust_checks(): void
    {
        $script = file_get_contents(dirname(__DIR__, 2).'/deploy.sh');
        $firstConfigSource = strpos($script, '[ -f "$APP_PATH/deploy.config" ] && source "$APP_PATH/deploy.config"');

        $this->assertNotFalse($firstConfigSource);
        foreach ([
            '[ -d "$APP_PATH/.git" ] || fail "$APP_PATH is not a Git checkout"',
            'git -C "$APP_PATH" status --porcelain',
            'git -C "$APP_PATH" branch --show-current',
        ] as $trustCheck) {
            $trustCheckPosition = strpos($script, $trustCheck);
            $this->assertNotFalse($trustCheckPosition);
            $this->assertLessThan(
                $firstConfigSource,
                $trustCheckPosition,
                "Adversarial deploy.config content must not execute before: {$trustCheck}"
            );
        }
    }

    public function test_deploy_only_reconciles_masters_payments_when_explicitly_requested(): void
    {
        $script = file_get_contents(dirname(__DIR__, 2).'/deploy.sh');
        $reconciliation = 'masters:reconcile-payments --apply';

        $this->assertStringContainsString($reconciliation, $script);
        $this->assertStringContainsString('--reconcile-masters-payments) RECONCILE_MASTERS_PAYMENTS=true', $script);
        $this->assertStringContainsString('if [ "$RECONCILE_MASTERS_PAYMENTS" = true ]; then', $script);
    }

    public function test_automated_deploy_can_pin_and_verify_an_exact_main_commit(): void
    {
        $script = file_get_contents(dirname(__DIR__, 2).'/deploy.sh');

        $this->assertStringContainsString('--expected-sha', $script);
        $this->assertStringContainsString('[ "$FETCHED_MAIN" != "$EXPECTED_SHA" ]', $script);
        $this->assertStringContainsString('merge --ff-only "$FETCHED_MAIN"', $script);
        $this->assertStringContainsString('[ "$REMOTE_HEAD" = "$FETCHED_MAIN" ]', $script);
        $this->assertStringContainsString('APP_PATH="${DEPLOY_APP_PATH_OVERRIDE:-$SCRIPT_PATH}"', $script);
        $this->assertStringContainsString('CANONICAL_APP_PATH="$APP_PATH"', $script);
        $this->assertSame(2, substr_count($script, 'APP_PATH="$CANONICAL_APP_PATH"'));
    }

    public function test_release_config_cannot_replace_cli_deployment_controls(): void
    {
        $script = file_get_contents(dirname(__DIR__, 2).'/deploy.sh');

        foreach ([
            'FETCHED_MAIN',
            'EXPECTED_SHA',
            'RECONCILE_MASTERS_PAYMENTS',
            'REQUESTED_BRANCH',
            'SKIP_MIGRATIONS',
            'SKIP_DEPS',
            'LIVE_DEPLOY',
            'APP_IS_DOWN',
            'APPROVED_MIGRATIONS_B64',
            'PREFLIGHT_DIR',
        ] as $control) {
            $this->assertStringContainsString('LOCKED_'.$control.'="$'.$control.'"', $script);
            $this->assertStringContainsString($control.'="$LOCKED_'.$control.'"', $script);
        }
    }

    public function test_github_deployment_is_manual_and_does_not_invoke_payment_reconciliation(): void
    {
        $workflow = file_get_contents(dirname(__DIR__, 2).'/.github/workflows/deploy.yml');

        $this->assertStringContainsString('workflow_dispatch:', $workflow);
        $this->assertStringContainsString('approved_migrations:', $workflow);
        $this->assertStringNotContainsString("\n  push:", $workflow);
        $this->assertStringNotContainsString("\n  pull_request:", $workflow);
        $this->assertStringContainsString('environment: production', $workflow);
        $this->assertStringContainsString('cancel-in-progress: false', $workflow);
        $this->assertStringContainsString('SERVER_APP_PATH: ${{ secrets.SERVER_APP_PATH }}', $workflow);
        $this->assertStringContainsString('git show "$DEPLOY_SHA:deploy.sh" > "$EXACT_DEPLOY_SCRIPT"', $workflow);
        $this->assertStringContainsString('--approved-migrations-b64 "$APPROVED_MIGRATIONS_B64"', $workflow);
        $this->assertStringNotContainsString('--reconcile-masters-payments', $workflow);
    }

    public function test_migration_preflight_accepts_only_the_exact_pending_approved_set(): void
    {
        $migrationA = 'database/migrations/2026_09_01_000000_first.php';
        $migrationB = 'database/migrations/2026_09_02_000000_second.php';
        $result = $this->runMigrationPreflight(
            [$migrationA, $migrationB],
            [$migrationA, $migrationB],
            ['2026_09_01_000000_first'],
            [$migrationB]
        );

        $this->assertSame(0, $result['exitCode'], $result['stderr']);
        $this->assertSame($migrationB."\n", $result['pending']);
        $this->assertStringContainsString('1 exact pending migration(s) approved', $result['stdout']);
    }

    public function test_migration_preflight_parses_a_quoted_multiline_release_allowlist(): void
    {
        $migrationA = 'database/migrations/2026_09_01_000000_first.php';
        $migrationB = 'database/migrations/2026_09_02_000000_second.php';
        $config = "RUN_MIGRATIONS=true\nMIGRATION_PATHS=\"\n  {$migrationA}\n  {$migrationB}\n\"\n";

        $result = $this->runMigrationPreflight(
            [$migrationA, $migrationB],
            [$migrationA, $migrationB],
            ['2026_09_01_000000_first'],
            [$migrationB],
            $config
        );

        $this->assertSame(0, $result['exitCode'], $result['stderr']);
        $this->assertSame($migrationB."\n", $result['pending']);
    }

    public function test_migration_preflight_rejects_duplicate_or_malformed_allowlist_definitions(): void
    {
        $migration = 'database/migrations/2026_09_01_000000_first.php';
        $duplicateConfig = "RUN_MIGRATIONS=true\nMIGRATION_PATHS=\"{$migration}\"\nMIGRATION_PATHS=\"{$migration}\"\n";
        $malformedConfig = "RUN_MIGRATIONS=true\nMIGRATION_PATHS={$migration}\n";

        $duplicate = $this->runMigrationPreflight([$migration], [$migration], [], [$migration], $duplicateConfig);
        $this->assertSame(1, $duplicate['exitCode']);
        $this->assertStringContainsString('must not define MIGRATION_PATHS more than once', $duplicate['stderr']);

        $malformed = $this->runMigrationPreflight([$migration], [$migration], [], [$migration], $malformedConfig);
        $this->assertSame(1, $malformed['exitCode']);
        $this->assertStringContainsString('malformed MIGRATION_PATHS assignment', $malformed['stderr']);
    }

    public function test_migration_preflight_rejects_pending_target_migrations_when_migrations_are_disabled(): void
    {
        $migration = 'database/migrations/2026_09_01_000000_first.php';
        $disabledConfig = "RUN_MIGRATIONS=false\nMIGRATION_PATHS=\"\"\n";
        $result = $this->runMigrationPreflight([$migration], [], [], [], $disabledConfig);

        $this->assertSame(1, $result['exitCode']);
        $this->assertStringContainsString('Target migrations are pending while RUN_MIGRATIONS=false', $result['stderr']);
    }

    public function test_migration_preflight_allows_none_when_migrations_are_disabled_and_none_are_pending(): void
    {
        $migration = 'database/migrations/2026_09_01_000000_first.php';
        $disabledConfig = "RUN_MIGRATIONS=false\nMIGRATION_PATHS=\"\"\n";
        $result = $this->runMigrationPreflight(
            [$migration],
            [],
            ['2026_09_01_000000_first'],
            [],
            $disabledConfig
        );

        $this->assertSame(0, $result['exitCode'], $result['stderr']);
        $this->assertSame('', $result['pending']);
        $this->assertStringContainsString('migrations are disabled for this release', $result['stdout']);
    }

    public function test_migration_preflight_rejects_pending_paths_absent_from_release_allowlist(): void
    {
        $migrationA = 'database/migrations/2026_09_01_000000_first.php';
        $migrationB = 'database/migrations/2026_09_02_000000_second.php';
        $result = $this->runMigrationPreflight(
            [$migrationA, $migrationB],
            [$migrationA],
            [],
            [$migrationA, $migrationB]
        );

        $this->assertSame(1, $result['exitCode']);
        $this->assertStringContainsString('Pending migrations are not release-allowlisted', $result['stderr']);
    }

    public function test_migration_preflight_rejects_nonpending_or_missing_approvals(): void
    {
        $migrationA = 'database/migrations/2026_09_01_000000_first.php';
        $migrationB = 'database/migrations/2026_09_02_000000_second.php';

        $nonPending = $this->runMigrationPreflight(
            [$migrationA, $migrationB],
            [$migrationA, $migrationB],
            ['2026_09_01_000000_first'],
            [$migrationA, $migrationB]
        );
        $this->assertSame(1, $nonPending['exitCode']);
        $this->assertStringContainsString('Approval contains migrations that are not pending', $nonPending['stderr']);

        $missing = $this->runMigrationPreflight(
            [$migrationA, $migrationB],
            [$migrationA, $migrationB],
            ['2026_09_01_000000_first'],
            []
        );
        $this->assertSame(1, $missing['exitCode']);
        $this->assertStringContainsString('Pending migrations lack explicit per-run approval', $missing['stderr']);
    }

    public function test_incident_migration_is_not_approved_by_the_release_allowlist(): void
    {
        $incident = 'database/migrations/2026_09_15_120000_reconcile_wilson_masters_registration_incidents.php';
        $result = $this->runMigrationPreflight([$incident], [$incident], [], []);

        $this->assertSame(1, $result['exitCode']);
        $this->assertStringContainsString('Pending migrations lack explicit per-run approval', $result['stderr']);
    }

    /**
     * @param  list<string>  $targetMigrations
     * @param  list<string>  $allowlistedMigrations
     * @param  list<string>  $appliedMigrations
     * @param  list<string>  $approvedMigrations
     * @return array{exitCode: int, stdout: string, stderr: string, pending: string}
     */
    private function runMigrationPreflight(
        array $targetMigrations,
        array $allowlistedMigrations,
        array $appliedMigrations,
        array $approvedMigrations,
        ?string $configContents = null
    ): array {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ct-deploy-preflight-'.bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($directory));

        $files = [
            'config' => $directory.DIRECTORY_SEPARATOR.'deploy.config',
            'target' => $directory.DIRECTORY_SEPARATOR.'target-migrations',
            'applied' => $directory.DIRECTORY_SEPARATOR.'applied-migrations',
            'approved' => $directory.DIRECTORY_SEPARATOR.'approved-migrations',
            'pending' => $directory.DIRECTORY_SEPARATOR.'pending-migrations',
        ];

        file_put_contents(
            $files['config'],
            $configContents ?? "RUN_MIGRATIONS=true\nMIGRATION_PATHS=\"".implode(' ', $allowlistedMigrations)."\"\n"
        );
        file_put_contents($files['target'], $this->lineFile($targetMigrations));
        file_put_contents($files['applied'], $this->lineFile($appliedMigrations));
        file_put_contents($files['approved'], $this->lineFile($approvedMigrations));

        $command = [
            PHP_BINARY,
            dirname(__DIR__, 2).'/scripts/deployment-migration-preflight.php',
            '--deploy-config='.$files['config'],
            '--target-migrations='.$files['target'],
            '--applied-migrations='.$files['applied'],
            '--approved-migrations='.$files['approved'],
            '--pending-output='.$files['pending'],
        ];
        $pipes = [];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        $pending = is_file($files['pending']) ? (string) file_get_contents($files['pending']) : '';

        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($directory);

        return compact('exitCode', 'stdout', 'stderr', 'pending');
    }

    /** @param list<string> $lines */
    private function lineFile(array $lines): string
    {
        return $lines === [] ? '' : implode("\n", $lines)."\n";
    }
}
