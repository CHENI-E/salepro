<?php
namespace Modules\VCardNfc\Tests;

use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\VCardNfc\Entities\VCardProfile;
use Modules\VCardNfc\Entities\NfcCard;
use Modules\VCardNfc\Http\Controllers\PublicVCardController;
use Modules\VCardNfc\Http\Controllers\VCardDesignController;
use Modules\VCardNfc\Http\Controllers\VCardProfileController;
use Modules\VCardNfc\Support\ProfileData;
use Modules\VCardNfc\Support\ProfilePhoto;
use Modules\VCardNfc\Support\TemplateCatalog;

/** SQLite memory only; never migrate a shared development database. */
class TemplateIntegrationTest extends TestCase
{
    public function createApplication()
    {
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $app['config']->set('database.default', 'vcard_test');
        $app['config']->set('database.connections.vcard_test', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
        $app['config']->set('session.driver', 'array');
        $app['config']->set('cache.default', 'array');
        $app['view']->addNamespace('vcardnfc', dirname(__DIR__).'/Resources/views');
        return $app;
    }
    protected function setUp(): void
    {
        parent::setUp();
        foreach (glob(dirname(__DIR__).'/Database/Migrations/*.php') as $file) (require $file)->up();
    }
    private function profile(array $extra = []): VCardProfile
    {
        $p = VCardProfile::create($extra + ['name' => 'Amina Rahman', 'slug' => 'amina-rahman', 'designation' => 'Design Director', 'company' => 'Studio North', 'phone' => '+8801700000000', 'whatsapp' => '+8801700000000', 'email' => 'amina@example.com', 'website' => 'https://example.com', 'address' => 'Dhaka, Bangladesh', 'bio' => 'Thoughtful design. Lasting connections.', 'is_active' => true, 'user_id' => 41, 'linked_user_id' => 42, 'employee_id' => 43]);
        $p->socialLinks()->create(['platform' => 'linkedin', 'url' => 'https://example.com/amina', 'sort_order' => 1]);
        return $p;
    }
    public function test_all_designs_switch_and_render_preserving_profiles_and_links(): void
    {
        $p = $this->profile();
        $card = NfcCard::create(['vcard_profile_id' => $p->id, 'token' => 'permanent-token', 'label' => 'Desk', 'is_active' => true]);
        $p->refresh();
        $before = $p->getAttributes(); unset($before['updated_at'], $before['template_key']);
        $social = $p->socialLinks->toArray();
        $public = new PublicVCardController();
        $vcf = $public->vcf(Request::create('/'), $p->slug)->getContent();
        $qr = $public->qr(Request::create('/'), $p->slug)->getContent();
        $nfc = $public->nfc(Request::create('/'), $card->token)->getTargetUrl();
        self::assertCount(20, TemplateCatalog::all());
        foreach (TemplateCatalog::all() as $key => $label) {
            (new VCardProfileController())->selectTemplate(Request::create('/', 'PUT', ['template_key' => $key, 'slug' => 'hijacked', 'name' => 'Overwritten', 'user_id' => 999, 'social_links' => [], 'is_active' => false, 'remove_profile_photo' => true]), $p);
            $p->refresh();
            $after = $p->getAttributes(); unset($after['template_key'], $after['updated_at']);
            self::assertSame($before, $after, $key);
            self::assertSame($social, $p->socialLinks->toArray());
            self::assertSame($key, $p->template_key);
            $html = $public->show(Request::create('/vcard/'.$p->slug), $p->slug)->render();
            self::assertStringContainsString('Amina Rahman', $html, $key);
            self::assertStringContainsString('/vcard/amina-rahman/contact.vcf', $html, $key);
            self::assertStringContainsString('/vcard/amina-rahman/qr.svg', $html, $key);
            self::assertStringNotContainsString('vCardPro', $html);
            self::assertStringNotContainsString('href="mailto:<', $html);
            self::assertStringContainsString('mailto:amina@example.com', $html);
            self::assertSame($vcf, $public->vcf(Request::create('/'), $p->slug)->getContent());
            self::assertSame($qr, $public->qr(Request::create('/'), $p->slug)->getContent());
            self::assertSame($nfc, $public->nfc(Request::create('/'), $card->token)->getTargetUrl());
        }
        self::assertStringContainsString('<svg', $qr);
        self::assertStringContainsString('BEGIN:VCARD', $vcf);
    }
    public function test_escape_urls_empty_fields_rtl_and_private_data_allowlist(): void
    {
        $p = $this->profile(['name' => '<script>alert(1)</script>', 'bio' => '"><img src=x onerror=alert(1)>', 'website' => 'javascript:alert(1)', 'email' => 'bad@example.com?body=secret', 'profile_photo' => '../../private.png']);
        $p->socialLinks()->create(['platform' => 'x', 'url' => 'data:text/html,secret', 'sort_order' => 2]);
        $p->setRelation('linkedUser', (object) ['password' => 'PRIVATE_SECRET']);
        $p->setRelation('employee', (object) ['address' => 'PRIVATE_ADDRESS']);
        $data = ProfileData::fromProfile($p);
        self::assertNull($data->website);
        self::assertNull($data->email);
        self::assertNull($data->profile_photo);
        self::assertCount(1, $data->socialLinks);
        foreach (['linkedUser', 'employee', 'user_id'] as $key) self::assertFalse(property_exists($data, $key));
        app()->setLocale('ar');
        foreach (TemplateCatalog::all() as $key => $label) {
            $html = view('vcardnfc::templates.'.$key, ['vcard' => $data])->render();
            self::assertStringContainsString('dir="rtl"', $html);
            self::assertStringNotContainsString('�', $html);
            foreach (['<script>alert(1)</script>', '<img src=x', 'javascript:', 'PRIVATE_'] as $bad) self::assertStringNotContainsString($bad, $html);
            $empty = new VCardProfile(['slug' => 'empty', 'name' => 'ليلى']);
            $empty->setRelation('socialLinks', collect());
            self::assertStringContainsString('ليلى', view('vcardnfc::templates.'.$key, ['vcard' => ProfileData::fromProfile($empty)])->render());
        }
    }
    public function test_legacy_gallery_validation_and_route_protection(): void
    {
        $p = $this->profile();
        self::assertSame('vcardnfc::public.profile', (new PublicVCardController())->show(Request::create('/'), $p->slug)->name());
        $compact = view('vcardnfc::profiles.template-gallery', ['profile' => $p])->render();
        self::assertStringContainsString('Original SalePro', $compact);
        self::assertStringContainsString('Legacy renderer', $compact);
        self::assertStringContainsString('Change Design', $compact);
        self::assertStringNotContainsString('name="template_key"', $compact);

        $gallery = (new VCardDesignController())->index(Request::create('/vcard-nfc/designs?profile='.$p->id));
        self::assertSame('vcardnfc::designs.index', $gallery->name());
        self::assertTrue($gallery->getData()['selectedProfile']->is($p));
        self::assertCount(20, $gallery->getData()['templates']);
        foreach (['../../private', 'unknown', '<script>'] as $invalid) {
            try {
                (new VCardProfileController())->selectTemplate(Request::create('/', 'PUT', ['template_key' => $invalid]), $p);
                self::fail('Invalid template accepted');
            } catch (\Illuminate\Validation\ValidationException $e) { self::assertArrayHasKey('template_key', $e->errors()); }
        }
        self::assertNull($p->refresh()->template_key);
        $route = app('router')->getRoutes()->getByName('vcardnfc.profiles.template');
        foreach (['auth', 'active', 'module.access:vcardnfc', 'web'] as $middleware) self::assertContains($middleware, $route->gatherMiddleware());
        $galleryRoute = app('router')->getRoutes()->getByName('vcardnfc.designs.index');
        foreach (['auth', 'active', 'module.access:vcardnfc', 'web'] as $middleware) self::assertContains($middleware, $galleryRoute->gatherMiddleware());
    }

    public function test_gallery_targets_one_profile_and_supports_multiple_profiles(): void
    {
        $first = $this->profile(['name' => 'First Profile', 'slug' => 'first-profile']);
        $second = $this->profile(['name' => 'Second Profile', 'slug' => 'second-profile']);

        $unselected = (new VCardDesignController())->index(Request::create('/vcard-nfc/designs'));
        self::assertNull($unselected->getData()['selectedProfile']);
        self::assertCount(2, $unselected->getData()['profiles']);

        $selected = (new VCardDesignController())->index(Request::create('/vcard-nfc/designs?profile='.$second->id));
        self::assertTrue($selected->getData()['selectedProfile']->is($second));

        $beforeFirst = $first->fresh()->getRawOriginal();
        $beforeSecond = $second->fresh()->getRawOriginal();
        unset($beforeSecond['template_key'], $beforeSecond['updated_at']);
        $response = (new VCardProfileController())->selectTemplate(
            Request::create('/', 'PUT', ['template_key' => 'studio', 'return_to' => 'gallery']),
            $second
        );

        self::assertSame($beforeFirst, $first->fresh()->getRawOriginal());
        $afterSecond = $second->fresh()->getRawOriginal();
        unset($afterSecond['template_key'], $afterSecond['updated_at']);
        self::assertSame($beforeSecond, $afterSecond);
        self::assertSame('studio', $second->fresh()->template_key);
        self::assertStringContainsString('/vcard-nfc/designs?profile='.$second->id, $response->getTargetUrl());
    }

    public function test_local_assets_honor_the_saas_asset_prefix(): void
    {
        config()->set('database.connections.saleprosaas_landlord', ['driver' => 'mysql']);

        $profile = $this->profile([
            'profile_photo' => 'vcards/profiles/amina.webp',
            'template_key' => 'minimal',
        ]);
        $data = ProfileData::fromProfile($profile);

        self::assertSame(asset('../../storage/vcards/profiles/amina.webp'), $data->profile_photo_url);

        $publicProfile = $this->profile([
            'slug' => 'public-photo',
            'profile_photo' => 'modules/vcard/public-photo.webp',
        ]);
        self::assertSame(
            asset('../../modules/vcard/public-photo.webp'),
            ProfileData::fromProfile($publicProfile)->profile_photo_url
        );

        $publicHtml = view('vcardnfc::templates.minimal', ['vcard' => $data])->render();
        self::assertStringContainsString(global_asset('vendor/vcardnfc/templates.css'), $publicHtml);

        $galleryHtml = view('vcardnfc::profiles.template-gallery', ['profile' => $profile])->render();
        self::assertStringContainsString(global_asset('vendor/vcardnfc/previews/minimal.png'), $galleryHtml);

        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__).'/Resources/views'));
        foreach ($views as $view) {
            if (!$view->isFile() || !str_ends_with($view->getFilename(), '.blade.php')) {
                continue;
            }

            $source = file_get_contents($view->getPathname());
            if (str_contains($source, 'asset(')) {
                self::assertStringContainsString(
                    '$asset_prefix = $asset_prefix ?? (!config(\'database.connections.saleprosaas_landlord\') ? \'\' : \'../../\');',
                    $source,
                    $view->getPathname()
                );
            }
            self::assertDoesNotMatchRegularExpression('/\basset\(\s*[\'\"]/', $source, $view->getPathname());
            self::assertStringNotContainsString('Storage::url(', $source, $view->getPathname());
        }
    }

    public function test_profile_photos_are_stored_in_a_created_public_module_directory(): void
    {
        $originalPublicPath = public_path();
        $temporaryPublicPath = sys_get_temp_dir() . '/salepro-vcard-' . bin2hex(random_bytes(8));

        app()->usePublicPath($temporaryPublicPath);

        try {
            $path = ProfilePhoto::store(UploadedFile::fake()->create('avatar.png', 1, 'image/png'));

            self::assertStringStartsWith('modules/vcard/', $path);
            self::assertDirectoryExists($temporaryPublicPath . '/modules/vcard');
            self::assertFileExists($temporaryPublicPath . '/' . $path);

            ProfilePhoto::delete($path);
            self::assertFileDoesNotExist($temporaryPublicPath . '/' . $path);
        } finally {
            app()->usePublicPath($originalPublicPath);
            if (is_dir($temporaryPublicPath)) {
                \Illuminate\Support\Facades\File::deleteDirectory($temporaryPublicPath);
            }
        }
    }

    public function test_profile_photo_paths_reject_traversal_and_active_content(): void
    {
        $originalPublicPath = public_path();
        $temporaryPublicPath = sys_get_temp_dir() . '/salepro-vcard-boundary-' . bin2hex(random_bytes(8));
        app()->usePublicPath($temporaryPublicPath);

        try {
            File::ensureDirectoryExists($temporaryPublicPath . '/modules/vcard');
            File::put($temporaryPublicPath . '/modules/vcard/sentinel.php', '<?php echo "unsafe";');

            foreach ([
                'modules/vcard/sentinel.php',
                'modules/vcard/image.svg',
                'modules/vcard/../sentinel.jpg',
                'modules/vcard/nested/photo.jpg',
                'vcards/profiles/../../private.jpg',
                'vcards/profiles/card.html',
            ] as $path) {
                self::assertFalse(ProfilePhoto::isSupportedPath($path), $path);
                self::assertNull(ProfilePhoto::url($path), $path);
                self::assertNull(ProfilePhoto::contents($path), $path);
                ProfilePhoto::delete($path);
            }

            self::assertFileExists($temporaryPublicPath . '/modules/vcard/sentinel.php');
            foreach (['modules/vcard/photo.jpg', 'modules/vcard/photo.JPEG', 'modules/vcard/photo.png', 'modules/vcard/photo.webp'] as $path) {
                self::assertTrue(ProfilePhoto::isSupportedPath($path), $path);
            }
        } finally {
            app()->usePublicPath($originalPublicPath);
            if (is_dir($temporaryPublicPath)) {
                File::deleteDirectory($temporaryPublicPath);
            }
        }
    }

    public function test_legacy_profile_photos_remain_readable_embeddable_and_deletable(): void
    {
        Storage::fake('public');
        $path = 'vcards/profiles/legacy/avatar.png';
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        Storage::disk('public')->put($path, $png);

        self::assertSame($png, ProfilePhoto::contents($path));
        self::assertStringStartsWith('image/png', (string) ProfilePhoto::mimeType($path));
        self::assertSame(asset('storage/'.$path), ProfilePhoto::url($path));

        $profile = $this->profile(['profile_photo' => $path]);
        $vcf = (new PublicVCardController())->vcf(Request::create('/'), $profile->slug)->getContent();
        self::assertStringContainsString('PHOTO;ENCODING=b;TYPE=PNG:', $vcf);

        ProfilePhoto::delete($path);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_profile_photo_validation_rejects_spoofed_active_and_oversized_files(): void
    {
        $validate = new \ReflectionMethod(VCardProfileController::class, 'validateProfile');
        $controller = new VCardProfileController();

        $files = [
            UploadedFile::fake()->createWithContent('shell.php', '<?php echo "owned";'),
            UploadedFile::fake()->createWithContent('active.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            UploadedFile::fake()->create('oversized.png', 3073, 'image/png'),
            UploadedFile::fake()->createWithContent('spoofed.jpg', '<html><script>alert(1)</script></html>'),
        ];

        foreach ($files as $file) {
            $request = Request::create('/', 'POST', [
                'slug' => 'security-boundary',
                'name' => 'Security Boundary',
                'is_active' => true,
            ], [], ['profile_photo' => $file]);

            try {
                $validate->invoke($controller, $request);
                self::fail('Unsafe upload accepted: '.$file->getClientOriginalName());
            } catch (ValidationException $exception) {
                self::assertArrayHasKey('profile_photo', $exception->errors());
            }
        }

        $validPng = UploadedFile::fake()->createWithContent(
            'valid.png',
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=')
        );
        $validRequest = Request::create('/', 'POST', [
            'slug' => 'valid-image',
            'name' => 'Valid Image',
            'is_active' => true,
        ], [], ['profile_photo' => $validPng]);
        self::assertSame('valid.png', $validate->invoke($controller, $validRequest)['profile_photo']->getClientOriginalName());
    }

    public function test_inactive_profiles_are_unavailable(): void
    {
        $p = $this->profile(['is_active' => false, 'template_key' => 'minimal']);
        foreach (['show', 'qr', 'vcf'] as $action) {
            try {
                (new PublicVCardController())->{$action}(Request::create('/'), $p->slug);
                self::fail('Inactive profile exposed by '.$action);
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) { self::assertSame(VCardProfile::class, $e->getModel()); }
        }
        $card = NfcCard::create(['vcard_profile_id' => $p->id, 'token' => 'inactive-profile', 'is_active' => true]);
        try {
            (new PublicVCardController())->nfc(Request::create('/'), $card->token);
            self::fail('Inactive NFC destination exposed');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { self::assertSame(404, $e->getStatusCode()); }
    }
    public function test_existing_module_authorization_boundary_and_migration_rollback(): void
    {
        $schema = \Illuminate\Support\Facades\Schema::getFacadeRoot();
        $schema->create('roles', function ($t) { $t->id(); $t->boolean('is_active'); });
        $schema->create('permissions', function ($t) { $t->id(); $t->string('name'); $t->string('guard_name'); });
        $schema->create('role_has_permissions', function ($t) { $t->integer('role_id'); $t->integer('permission_id'); });
        $db = \Illuminate\Support\Facades\DB::getFacadeRoot();
        foreach ([1, 5, 9] as $id) $db->table('roles')->insert(['id' => $id, 'is_active' => true]);
        $db->table('permissions')->insert(['id' => 1, 'name' => 'module.vcardnfc.access', 'guard_name' => 'web']);
        // Isolate the installed/business switch, retaining real user and role permission checks.
        $access = new class extends \App\Services\ModuleAccessService {
            public function businessEnabled(string $module): bool { return true; }
        };
        $middleware = new \App\Http\Middleware\EnsureModuleAccess($access);
        $profile = $this->profile();
        $before = $profile->getAttributes();
        foreach ([null, new \App\Models\User(['role_id' => 1, 'is_active' => false]), new \App\Models\User(['role_id' => 5, 'is_active' => true]), new \App\Models\User(['role_id' => 9, 'is_active' => true])] as $user) {
            $request = Request::create('/', 'PUT', ['template_key' => 'beauty']);
            $request->setUserResolver(fn () => $user);
            try {
                $middleware->handle($request, fn () => (new VCardProfileController())->selectTemplate($request, $profile), 'vcardnfc');
                self::fail('Unauthorized selection accepted');
            } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
                self::assertNull($profile->fresh()->template_key);
            }
        }
        $db->table('role_has_permissions')->insert(['role_id' => 9, 'permission_id' => 1]);
        foreach ([1, 9] as $role) {
            $request = Request::create('/', 'PUT', ['template_key' => 'beauty']);
            $request->setUserResolver(fn () => new \App\Models\User(['role_id' => $role, 'is_active' => true]));
            self::assertSame(302, $middleware->handle($request, fn () => (new VCardProfileController())->selectTemplate($request, $profile), 'vcardnfc')->getStatusCode());
        }
        $migration = require dirname(__DIR__).'/Database/Migrations/2026_10_11_000001_add_template_key_to_vcard_profiles_table.php';
        $migration->down();
        self::assertFalse($schema->hasColumn('vcard_profiles', 'template_key'));
        self::assertSame($before['slug'], $profile->fresh()->slug);
        self::assertSame($before['linked_user_id'], $profile->fresh()->linked_user_id);
        $migration->up();
        self::assertNull($profile->fresh()->template_key);
    }

}
