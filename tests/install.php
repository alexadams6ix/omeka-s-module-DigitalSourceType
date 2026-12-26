<?php

/**
 * Installs Omeka S into an empty database, with a person who may do everything.
 * php tests/install.php <folder of Omeka S> <address> <password> prints a key for the API.
 */

[, $omeka, $address, $password] = $argv;
require "$omeka/bootstrap.php";

$services = Omeka\Mvc\Application::init(require OMEKA_PATH . '/application/config/application.config.php')->getServiceManager();
$services->get('Router')->setRequestUri(new Laminas\Uri\Http($address));
$installer = $services->get('Omeka\Installer');
$installer->registerVars(Omeka\Installation\Task\CreateFirstUserTask::class, [
    'name' => 'Test',
    'email' => 'test@example.com',
    'password-confirm' => ['password' => $password],
]);
$installer->registerVars(Omeka\Installation\Task\AddDefaultSettingsTask::class, [
    'administrator_email' => 'test@example.com',
    'installation_title' => 'Test',
    'time_zone' => 'UTC',
    'locale' => 'en_US',
]);
if (!$installer->install()) {
    fwrite(STDERR, implode("\n", $installer->getErrors()) . "\n");
    exit(1);
}

$entityManager = $services->get('Omeka\EntityManager');
$key = new Omeka\Entity\ApiKey();
$key->setId();
$key->setLabel('Test');
$key->setOwner($entityManager->getRepository(Omeka\Entity\User::class)->findOneBy(['email' => 'test@example.com']));
$credential = $key->setCredential();
$entityManager->persist($key);
$entityManager->flush();

echo "key_identity={$key->getId()}&key_credential=$credential";
