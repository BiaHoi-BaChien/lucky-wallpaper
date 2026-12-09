<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class HostingerHtaccessTest extends TestCase
{
    public function test_both_apache_access_control_variants_deny_environment_files_without_rewriting(): void
    {
        $htaccess = file_get_contents(dirname(__DIR__, 2).'/.htaccess');
        $this->assertIsString($htaccess);

        preg_match_all('/<FilesMatch "([^"]+)">([^<]+)<\/FilesMatch>/', $htaccess, $rules, PREG_SET_ORDER);
        foreach (['Require all denied', 'Deny from all'] as $directive) {
            $patterns = array_column(array_filter($rules, fn ($rule) => str_contains($rule[2], $directive)), 1);
            foreach (['.env', '.ENV', '.env.production'] as $file) {
                $this->assertNotEmpty(array_filter($patterns, fn ($pattern) => preg_match('~'.$pattern.'~', $file)));
            }
            foreach (['index.php', 'app.js', 'site-icon.png'] as $file) {
                $this->assertEmpty(array_filter($patterns, fn ($pattern) => preg_match('~'.$pattern.'~', $file)));
            }
        }
    }

    public function test_it_denies_hidden_files_before_serving_existing_files(): void
    {
        $htaccess = file_get_contents(dirname(__DIR__, 2).'/.htaccess');
        $this->assertIsString($htaccess);

        $deny = strpos($htaccess, 'RewriteRule (^|/)\\. - [F,L,NC]');
        $existingFile = strpos($htaccess, 'RewriteCond %{REQUEST_FILENAME} !-f');
        $this->assertNotFalse($deny);
        $this->assertNotFalse($existingFile);
        $this->assertLessThan($existingFile, $deny);
    }

    public function test_it_routes_the_deployment_root_before_existing_directory_checks(): void
    {
        $htaccess = file_get_contents(dirname(__DIR__, 2).'/.htaccess');

        $this->assertIsString($htaccess);

        $rootRulePosition = strpos($htaccess, 'RewriteRule ^$ index.php [L]');
        $directoryCheckPosition = strpos($htaccess, 'RewriteCond %{REQUEST_FILENAME} !-d');

        $this->assertNotFalse($rootRulePosition);
        $this->assertNotFalse($directoryCheckPosition);
        $this->assertLessThan($directoryCheckPosition, $rootRulePosition);
    }
}
