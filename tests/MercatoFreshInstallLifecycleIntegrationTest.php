<?php
namespace ProcessWire;

$site = realpath((string) getenv('MERCATO_FRESH_SITE'));
$guardToken = (string) getenv('MERCATO_FRESH_GUARD_TOKEN');
$confirmation = (string) getenv('MERCATO_FRESH_CONFIRM');
$requiredConfirmation = 'I_UNDERSTAND_THIS_CREATES_AND_DROPS_A_DISPOSABLE_DATABASE';
if (!$site || $guardToken === '' || $confirmation !== $requiredConfirmation) {
    echo "Mercato fresh install lifecycle integration test skipped (use scripts/run-fresh-install.php).\n";
    exit(0);
}
if (!preg_match('#/(?:private/)?tmp/mercato-fresh-install-[a-f0-9]{12}$#D', $site)) {
    throw new \RuntimeException('Fresh-install site path failed the disposable ownership guard.');
}
if (!preg_match('/^[a-f0-9]{32}$/D', $guardToken)) {
    throw new \RuntimeException('Fresh-install database token failed the ownership guard.');
}

$_SERVER['HTTP_HOST'] = 'mercato-fresh.invalid';
$_SERVER['SERVER_NAME'] = 'mercato-fresh.invalid';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $site . '/index.php';

require $site . '/wire/core/ProcessWire.php';
$config = ProcessWire::buildConfig($site);
if (!preg_match('/^mercato_codex_fresh_[a-f0-9]{12}$/D', (string) $config->dbName)) {
    throw new \RuntimeException('Fresh-install database name failed the disposable ownership guard.');
}
$wire = new ProcessWire($config);
$wire->set('page', $wire->pages->get('/'));
$superuser = $wire->users->get((int) $wire->config->superUserPageID);
if (!$superuser || !$superuser->id) throw new \RuntimeException('Fresh ProcessWire superuser was not created.');
$wire->users->setCurrentUser($superuser);

$expect = static function (bool $condition, string $message): void {
    if (!$condition) throw new \RuntimeException($message);
};
$modules = $wire->modules;
$database = $wire->database;
$guard = $database->query('SELECT token FROM mercato_fresh_install_guard LIMIT 1')->fetchColumn();
$expect(is_string($guard) && hash_equals($guardToken, $guard), 'Fresh database ownership marker is missing or mismatched.');

$expect(!$modules->isInstalled('Mercato'), 'Mercato was unexpectedly installed in the fresh ProcessWire database.');
$expect(!$modules->isInstalled('ProcessMercato'), 'ProcessMercato was unexpectedly installed in the fresh ProcessWire database.');
$preinstallTemplate = $wire->templates->get('mrc-product');
$preinstallField = $wire->fields->get('mrc_price');
$expect(!$preinstallTemplate || !(bool) $preinstallTemplate->id, 'Mercato product template existed before module installation.');
$expect(!$preinstallField || !(bool) $preinstallField->id, 'Mercato price field existed before module installation.');
$expect(!(bool) $wire->pages->get('/products/')->id, 'Mercato products page existed before module installation.');

$modules->refresh();
$moduleInfo = $modules->getModuleInfo('Mercato');
$expect((int) ($moduleInfo['version'] ?? 0) > 0, 'Mercato runtime was not discovered by the module refresh.');
$expect((bool) $modules->install('Mercato'), 'Mercato installation returned false.');
$expect($modules->isInstalled('Mercato'), 'Mercato installation state was not persisted.');
$expect($modules->isInstalled('ProcessMercato'), 'Mercato did not install its ProcessMercato companion.');
$expect($modules->isInstalled('InputfieldMercatoVariants'), 'Fresh install did not install the structured variant inputfield.');
$expect($modules->isInstalled('FieldtypeMercatoVariants'), 'Fresh install did not install the atomic variant fieldtype.');

/** @var Mercato $commerce */
$commerce = $modules->get('Mercato');
$expect($commerce instanceof Mercato, 'Freshly installed Mercato could not be loaded.');
$expect($commerce->getInstalledSchemaVersion() === Mercato::SCHEMA_VERSION, 'Fresh install did not reach the current Mercato schema version.');

$safeConfig = (array) $modules->getConfig('Mercato');
$safeConfig['production'] = false;
$safeConfig['enabled_payment_methods'] = ['demo'];
$safeConfig['push_notifications_enabled'] = false;
$safeConfig['analytics_enabled'] = false;
$safeConfig['notification_sender_email'] = '';
$modules->saveConfig('Mercato', $safeConfig);
$storedConfig = (array) $modules->getConfig('Mercato');
$expect(empty($storedConfig['production']), 'Disposable fresh install unexpectedly enabled production mode.');
$expect(($storedConfig['enabled_payment_methods'] ?? []) === ['demo'], 'Disposable fresh install did not persist the safe demo gateway configuration.');
$expect(empty($storedConfig['push_notifications_enabled']) && empty($storedConfig['analytics_enabled']), 'Disposable fresh install enabled an external-effect integration.');

$schemaIds = [];
foreach (['mrc-product', 'mrc-order', 'mrc-discount', 'mrc-collection'] as $name) {
    $schemaIds['template:' . $name] = (int) $wire->templates->get($name)->id;
    $expect($schemaIds['template:' . $name] > 0, "Fresh install is missing template: $name");
}
foreach (['mrc_price', 'mrc_payment_status', 'mrc_items', 'mrc_stock', 'mrc_variant_definition'] as $name) {
    $schemaIds['field:' . $name] = (int) $wire->fields->get($name)->id;
    $expect($schemaIds['field:' . $name] > 0, "Fresh install is missing field: $name");
}
$variantField = $wire->fields->get('mrc_variant_definition');
$productTemplate = $wire->templates->get('mrc-product');
$expect($variantField->type instanceof FieldtypeMercatoVariants, 'Fresh atomic variant field uses the wrong fieldtype.');
$expect($productTemplate->fieldgroup->hasField('mrc_variant_definition'), 'Fresh product template is missing the atomic variant field.');
$expect(!$productTemplate->fieldgroup->hasField('mrc_variant_options') && !$productTemplate->fieldgroup->hasField('mrc_variants'), 'Fresh product template still exposes legacy variant JSON fields.');
foreach (['mrc_variant_options', 'mrc_variants'] as $legacyName) {
    $legacyField = $wire->fields->get($legacyName);
    $expect(!$legacyField || !(int) $legacyField->id, "Fresh install unnecessarily created legacy field: {$legacyName}");
}

$permissionIds = [];
$permissionNames = [
    'mercato-admin', 'mercato-view-orders', 'mercato-edit-orders', 'mercato-refund-orders',
    'mercato-create-manual-orders', 'mercato-view-quotes', 'mercato-manage-quotes',
    'mercato-manage-products', 'mercato-manage-inventory', 'mercato-fulfil-orders',
    'mercato-manage-notifications', 'mercato-view-customers', 'mercato-manage-customers',
    'mercato-manage-privacy', 'mercato-manage-recovery', 'mercato-view-reports',
    'mercato-manage-discounts', 'mercato-manage-webhooks', 'mercato-launch-tools',
];
foreach ($permissionNames as $name) {
    $permissionIds[$name] = (int) $wire->permissions->get($name)->id;
    $expect($permissionIds[$name] > 0, "Fresh install is missing permission: $name");
}
$rolePermissions = [
    'mercato-customer' => [],
    'mercato-support' => [
        'page-edit', 'mercato-admin', 'mercato-view-orders', 'mercato-edit-orders',
        'mercato-view-quotes', 'mercato-manage-quotes', 'mercato-view-customers',
        'mercato-manage-customers', 'mercato-manage-recovery',
    ],
    'mercato-fulfilment' => [
        'page-edit', 'mercato-admin', 'mercato-view-orders', 'mercato-fulfil-orders',
        'mercato-manage-inventory',
    ],
    'mercato-catalog' => [
        'page-edit', 'mercato-admin', 'mercato-manage-products', 'mercato-manage-inventory',
        'mercato-manage-discounts', 'mercato-view-reports',
    ],
    'mercato-manager' => array_merge(['page-edit'], $permissionNames),
];
foreach ($rolePermissions as $name => $expectedPermissions) {
    $role = $wire->roles->get($name);
    $expect((int) $role->id > 0, "Fresh install is missing role: $name");
    foreach (array_merge(['page-edit'], $permissionNames) as $permissionName) {
        $expect(
            (bool) $role->hasPermission($permissionName) === in_array($permissionName, $expectedPermissions, true),
            "Fresh install role permission mismatch: $name / $permissionName"
        );
    }
}

$pageCounts = [];
foreach (['mrc-product', 'mrc-collection', 'mrc-discount', 'mrc-order'] as $templateName) {
    $pageCounts[$templateName] = $wire->pages->count('template=' . $wire->sanitizer->selectorValue($templateName) . ', include=all');
}
$expect($pageCounts['mrc-product'] > 0, 'Fresh install did not create demo products.');
$expect($pageCounts['mrc-collection'] > 0, 'Fresh install did not create demo collections.');
$expect($pageCounts['mrc-discount'] > 0, 'Fresh install did not create demo discounts.');
$expect((int) $wire->pages->get('/products/')->id > 0, 'Fresh install did not create /products/.');
$expect((int) $wire->pages->get('/collections/')->id > 0, 'Fresh install did not create /collections/.');
$expect((int) $wire->pages->get('/checkout/')->id > 0, 'Fresh install did not create /checkout/.');
$expect((int) $wire->pages->get('/checkout/success/')->id > 0, 'Fresh install did not create /checkout/success/.');

$firstProduct = $wire->pages->get('template=mrc-product, include=all, sort=id');
$expect((bool) ($firstProduct && $firstProduct->id), 'Fresh demo product lookup failed.');
$expect(trim((string) $firstProduct->title) !== '', 'Fresh demo product has no title.');
$expect((float) $firstProduct->mrc_price > 0, 'Fresh demo product has no positive price.');
$expect($firstProduct->mrc_variant_definition instanceof MercatoVariantsValue, 'Fresh demo product variant definition did not wake into its typed value.');
$search = $commerce->getReadApiResponse('products', ['q' => (string) $firstProduct->mrc_sku]);
$expect(!empty($search['ok']) && !empty($search['data']), 'Product search failed on a fresh install with no legacy variant fields.');

$templateHashes = [];
foreach (['mrc-storefront.php', 'mrc-products.php', 'mrc-product.php', 'mrc-checkout.php', 'mrc-success.php'] as $name) {
    $path = $wire->config->paths->templates . $name;
    $expect(is_file($path), "Fresh install did not copy storefront template: $name");
    $templateHashes[$name] = hash_file('sha256', $path);
}

foreach (['mercato_mcp_operations', 'mercato_push_devices', 'mercato_push_deliveries'] as $tableName) {
    $statement = $database->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :table');
    $statement->execute([':schema' => (string) $wire->config->dbName, ':table' => $tableName]);
    $expect((int) $statement->fetchColumn() === 1, "Fresh install did not create required table: $tableName");
}

$commerce->install();
$expect($commerce->getInstalledSchemaVersion() === Mercato::SCHEMA_VERSION, 'Idempotent installer repair changed the schema version.');
foreach ($pageCounts as $templateName => $count) {
    $expect($wire->pages->count('template=' . $wire->sanitizer->selectorValue($templateName) . ', include=all') === $count, "Installer repair duplicated $templateName pages.");
}
foreach ($schemaIds as $key => $id) {
    [$type, $name] = explode(':', $key, 2);
    $item = $type === 'template' ? $wire->templates->get($name) : $wire->fields->get($name);
    $expect((int) $item->id === $id, "Installer repair replaced schema item: $name");
}

$expect((bool) $modules->uninstall('ProcessMercato'), 'ProcessMercato uninstall returned false on the disposable fresh site.');
$expect((bool) $modules->uninstall('Mercato'), 'Mercato uninstall returned false on the disposable fresh site.');
$installedModuleRows = $database->query("SELECT class FROM modules WHERE class IN ('Mercato', 'ProcessMercato') ORDER BY class")->fetchAll(\PDO::FETCH_COLUMN);
$expect($installedModuleRows === [], 'Fresh-site uninstall state was not persisted in the modules table: ' . json_encode($installedModuleRows));

// ProcessWire 3.0.200 removes namespaced module rows correctly, but can retain the
// module object in this request's WireArray because its object key includes the
// namespace. Clear only an already-uninstalled stale entry so reinstall is tested
// without weakening the authoritative persistence assertion above.
$runtimeInstalledModules = array_values(array_filter(
    ['Mercato', 'ProcessMercato'],
    static fn(string $class): bool => $modules->isInstalled($class)
));
foreach ($runtimeInstalledModules as $class) $modules->remove($class);
$expect(!$modules->isInstalled('Mercato') && !$modules->isInstalled('ProcessMercato'), 'Could not clear a stale post-uninstall module instance: ' . json_encode($runtimeInstalledModules));
foreach ($pageCounts as $templateName => $count) {
    $expect($wire->pages->count('template=' . $wire->sanitizer->selectorValue($templateName) . ', include=all') === $count, "Uninstall changed preserved $templateName page count.");
}
foreach ($schemaIds as $key => $id) {
    [$type, $name] = explode(':', $key, 2);
    $item = $type === 'template' ? $wire->templates->get($name) : $wire->fields->get($name);
    $expect((int) $item->id === $id, "Uninstall removed or replaced preserved schema item: $name");
}
foreach ($permissionIds as $name => $id) {
    $expect((int) $wire->permissions->get($name)->id === $id, "Uninstall removed or replaced preserved permission: $name");
}
foreach ($templateHashes as $name => $hash) {
    $path = $wire->config->paths->templates . $name;
    $expect(is_file($path) && hash_file('sha256', $path) === $hash, "Uninstall removed or changed preserved storefront template: $name");
}

$expect((bool) $modules->install('Mercato'), 'Mercato reinstall returned false on the disposable fresh site.');
$expect($modules->isInstalled('Mercato') && $modules->isInstalled('ProcessMercato'), 'Mercato companion modules were not both installed after reinstall.');
$commerce = $modules->get('Mercato');
$expect($commerce instanceof Mercato, 'Reinstalled Mercato could not be loaded.');
$expect($commerce->getInstalledSchemaVersion() === Mercato::SCHEMA_VERSION, 'Reinstall did not restore the current schema version.');
foreach ($pageCounts as $templateName => $count) {
    $expect($wire->pages->count('template=' . $wire->sanitizer->selectorValue($templateName) . ', include=all') === $count, "Reinstall duplicated or removed $templateName pages.");
}
foreach ($schemaIds as $key => $id) {
    [$type, $name] = explode(':', $key, 2);
    $item = $type === 'template' ? $wire->templates->get($name) : $wire->fields->get($name);
    $expect((int) $item->id === $id, "Reinstall replaced preserved schema item: $name");
}
$expect($database->query('SELECT token FROM mercato_fresh_install_guard LIMIT 1')->fetchColumn() === $guardToken, 'Lifecycle operations changed the database ownership marker.');

$legacyOptions = '[{"id":"finish","label":"Finish","values":[{"id":"oak","label":"Oak"}]}]';
$legacyVariants = '[{"id":"oak","options":{"finish":"oak"},"sku":"MRC-MIGRATION-TEST-OAK","price":87.25,"stock":3}]';
$productTemplate = $wire->templates->get('mrc-product');
$productGroup = $productTemplate->fieldgroup;
foreach (['mrc_variant_options', 'mrc_variants'] as $name) {
    $field = new Field();
    $field->name = $name;
    $field->type = $modules->get('FieldtypeTextarea');
    $expect($wire->fields->save($field), "Could not create the schema-14 fixture field {$name}.");
    $productGroup->add($field);
}
$expect($wire->fieldgroups->save($productGroup), 'Could not attach schema-14 fixture fields.');

$legacyProduct = new Page();
$legacyProduct->template = $productTemplate;
$legacyProduct->parent = $wire->pages->get('/products/');
$legacyProduct->name = 'schema-14-variant-fixture';
$legacyProduct->title = 'Schema 14 variant fixture';
$expect($wire->pages->save($legacyProduct), 'Could not create the schema-14 fixture product.');
$legacyProductId = (int) $legacyProduct->id;
$legacyProduct->set('mrc_variant_options', $legacyOptions);
$legacyProduct->set('mrc_variants', '{invalid JSON');
$expect($wire->pages->saveField($legacyProduct, 'mrc_variant_options'), 'Could not save legacy options.');
$expect($wire->pages->saveField($legacyProduct, 'mrc_variants'), 'Could not save invalid JSON fixture.');
$expect($variantField->type->deletePageField($legacyProduct, $variantField), 'Could not recreate the missing schema-14 atomic row.');
$wire->pages->uncacheAll();
$legacyProduct = $wire->pages->get($legacyProductId);
$expect($legacyProduct->getUnformatted('mrc_variants') === '{invalid JSON', 'Invalid JSON fixture was not stored.');
$expect(!$legacyProduct->mrc_variant_definition->isStored(), 'Schema-14 fixture unexpectedly has an atomic row.');

$schema14Config = (array) $modules->getConfig('Mercato');
$schema14Config['installed_schema_version'] = MercatoVariantService::ATOMIC_SCHEMA_VERSION - 1;
$modules->saveConfig('Mercato', $schema14Config);
$commerce->set('installed_schema_version', $schema14Config['installed_schema_version']);
$blocked = false;
try {
    $commerce->install();
} catch (WireException $exception) {
    if (!str_contains($exception->getMessage(), 'invalid legacy JSON')) throw $exception;
    $blocked = true;
}
$expect($blocked, 'Migration accepted invalid legacy variant JSON.');
$expect($commerce->getInstalledSchemaVersion() === $schema14Config['installed_schema_version'], 'Failed migration advanced the schema version.');

$legacyProduct = $wire->pages->get($legacyProductId);
$legacyProduct->of(false);
$expect($legacyProduct->getUnformatted('mrc_variants') === '{invalid JSON', 'Failed migration changed the legacy variant row.');
$legacyProduct->set('mrc_variants', $legacyVariants);
$expect($wire->pages->saveField($legacyProduct, 'mrc_variants'), 'Could not repair the legacy variant fixture.');
$wire->pages->uncacheAll();

$failedSaveHook = $wire->addHookBefore('Pages::saveField', static function (HookEvent $event) use ($legacyProductId): void {
    $product = $event->arguments(0);
    if (!$product instanceof Page || (int) $product->id !== $legacyProductId || $event->arguments(1) !== 'mrc_variant_definition') return;
    $event->replace = true;
    $event->return = false;
});
$blocked = false;
try {
    $commerce->install();
} catch (WireException $exception) {
    if (!str_contains($exception->getMessage(), 'could not save the definition')) throw $exception;
    $blocked = true;
} finally {
    $wire->removeHook($failedSaveHook);
    $wire->pages->uncacheAll();
}
$expect($blocked, 'An unsuccessful atomic write did not fail the migration.');
$expect($commerce->getInstalledSchemaVersion() === $schema14Config['installed_schema_version'], 'Failed atomic write advanced the schema version.');

$commerce->install();
$expect($commerce->getInstalledSchemaVersion() === Mercato::SCHEMA_VERSION, 'Valid legacy definition did not complete the schema upgrade.');
$legacyProduct = $wire->pages->get($legacyProductId);
$definition = $commerce->variantService()->getDefinition($legacyProduct);
$expectedDefinition = MercatoVariantDefinition::normalize(json_decode($legacyOptions, true), json_decode($legacyVariants, true));
$expect($definition === $expectedDefinition, 'Migrated definition does not match the legacy options and variants.');
foreach (['mrc_variant_options' => $legacyOptions, 'mrc_variants' => $legacyVariants] as $name => $value) {
    $expect($legacyProduct->hasField($name) && $legacyProduct->getUnformatted($name) === $value, "Migration removed or changed the stored legacy row for {$name}.");
    $context = $legacyProduct->template->fieldgroup->getFieldContext($wire->fields->get($name));
    $expect((int) $context->collapsed === Inputfield::collapsedHidden, "Legacy field {$name} remains visible in the product editor.");
}

$search = $commerce->getReadApiResponse('products', ['q' => 'MRC-MIGRATION-TEST-OAK']);
$expect(count($search['data'] ?? []) === 1, 'Legacy read API did not search the migrated exact-variant SKU.');
$exportMethod = new \ReflectionMethod(ProcessMercato::class, 'getProductExportRows');
$exportRows = $exportMethod->invoke($modules->get('ProcessMercato'), $commerce);
$optionsColumn = array_search('variant_options_json', $exportRows[0], true);
$variantsColumn = array_search('variants_json', $exportRows[0], true);
$exportRows = array_column(array_slice($exportRows, 1), null, 0);
$exportRow = $exportRows[$legacyProductId] ?? [];
$expectedOptionsJson = json_encode($expectedDefinition['options'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$expectedVariantsJson = json_encode($expectedDefinition['variants'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$expect(($exportRow[$optionsColumn] ?? '') === $expectedOptionsJson, 'CSV export did not use migrated options.');
$expect(($exportRow[$variantsColumn] ?? '') === $expectedVariantsJson, 'CSV export did not use migrated variants.');

$commerce->variantService()->saveDefinition($legacyProduct, [], []);
$wire->pages->uncacheAll();
$commerce->install();
$legacyProduct = $wire->pages->get($legacyProductId);
$expect($commerce->variantService()->getDefinition($legacyProduct) === ['options' => [], 'variants' => []], 'Repair restored a migrated variant after explicit removal.');
$expect($legacyProduct->getUnformatted('mrc_variant_options') === $legacyOptions && $legacyProduct->getUnformatted('mrc_variants') === $legacyVariants, 'Atomic edits overwrote the preserved legacy rows.');
$search = $commerce->getReadApiResponse('products', ['q' => 'MRC-MIGRATION-TEST-OAK']);
$expect(($search['data'] ?? null) === [], 'Product search matched a retired legacy variant instead of the atomic field.');

echo sprintf(
    "Mercato fresh install, schema-14 variant upgrade, repair, uninstall preservation, and reinstall tests passed (module %d, schema %d, products %d, collections %d, discounts %d).\n",
    (int) ($moduleInfo['version'] ?? 0),
    Mercato::SCHEMA_VERSION,
    $pageCounts['mrc-product'],
    $pageCounts['mrc-collection'],
    $pageCounts['mrc-discount']
);
