<?php
// Export synthetic fixtures for local browser QA; no customer data or database writes.
$root = dirname(__DIR__, 3);
$output = $argv[1] ?? $root.'/storage/app/vcard-template-previews';
require $root.'/tests/bootstrap.php';
putenv('APP_ENV=testing'); putenv('DB_CONNECTION=sqlite'); putenv('DB_DATABASE=:memory:'); putenv('SESSION_DRIVER=array'); putenv('CACHE_DRIVER=array');
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$app['view']->addNamespace('vcardnfc', $root.'/Modules/VCardNfc/Resources/views');
$app['config']->set('session.driver', 'array');
Illuminate\Support\Facades\URL::forceRootUrl('http://127.0.0.1:8793');
$p = new Modules\VCardNfc\Entities\VCardProfile(['id'=>1, 'slug'=>'amina-rahman', 'name'=>'Amina Rahman', 'designation'=>'Design Director', 'company'=>'Studio North', 'phone'=>'+8801700000000', 'whatsapp'=>'+8801700000000', 'email'=>'amina@example.com', 'website'=>'https://example.com', 'address'=>'Dhaka, Bangladesh', 'bio'=>'Thoughtful design. Lasting connections. I help teams turn ambitious ideas into simple, useful experiences.', 'template_key'=>'executive']);
$p->id = 1;
$p->setRelation('socialLinks', collect([(object)['platform'=>'linkedin','url'=>'https://example.com','sort_order'=>1], (object)['platform'=>'instagram','url'=>'https://example.com','sort_order'=>2]]));
@mkdir($output, 0777, true);
copy($root.'/public/vendor/vcardnfc/templates.css', $output.'/templates.css');
foreach (Modules\VCardNfc\Support\TemplateCatalog::all() as $key=>$name) {
    $html = view('vcardnfc::templates.'.$key, ['vcard'=>Modules\VCardNfc\Support\ProfileData::fromProfile($p)])->render();
    $html = str_replace('/vendor/vcardnfc/templates.css', '/templates.css', $html);
    $html = str_replace('/vcard/amina-rahman/qr.svg', '/qr.svg', $html);
    file_put_contents($output.'/'.$key.'.html', $html);
}
copy($root.'/public/vendor/bootstrap/css/bootstrap.min.css', $output.'/bootstrap.css');
@mkdir($output.'/vendor/vcardnfc/previews', 0777, true);
foreach (glob($root.'/public/vendor/vcardnfc/previews/*.png') as $preview) copy($preview, $output.'/vendor/vcardnfc/previews/'.basename($preview));
$app->setLocale('ar'); $p->name='ليلى أحمد'; $p->designation='مديرة التصميم'; $p->company='استوديو الشمال'; $p->bio='تصميم مدروس وتجارب بسيطة تساعد الفرق على تحويل الأفكار إلى واقع.';
$html=view('vcardnfc::templates.executive',['vcard'=>Modules\VCardNfc\Support\ProfileData::fromProfile($p)])->render();
file_put_contents($output.'/rtl.html',str_replace(['/vendor/vcardnfc/templates.css','/vcard/amina-rahman/qr.svg'],['/templates.css','/qr.svg'],$html));
file_put_contents($output.'/qr.svg', (string)SimpleSoftwareIO\QrCode\Facades\QrCode::format('svg')->size(320)->generate('https://example.com/vcard/amina-rahman'));
$html=view('vcardnfc::profiles.template-gallery',['profile'=>$p])->render();
file_put_contents($output.'/gallery.html','<!doctype html><html lang="en"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/bootstrap.css"><body><main style="padding:16px">'.$html.'</main></body></html>');
echo "Exported 20 designs, RTL and gallery.\n";
