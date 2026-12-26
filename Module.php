<?php

namespace DigitalSourceType;

use DigitalSourceType\Form\ConfigForm;
use DigitalSourceType\Job\ReadExisting;
use Laminas\EventManager\Event;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\Mvc\Controller\AbstractController;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Adapter\ValueHydrator;
use Omeka\Api\Request;
use Omeka\Module\AbstractModule;

class Module extends AbstractModule
{
    /** Kept here because Omeka S knows no other class of a module while it installs it. */
    public const PROPERTY_SETTING = 'digital_source_type_property';

    private const NAMESPACE_URI = 'http://iptc.org/std/Iptc4xmpExt/2008-02-29/';

    public function getConfig()
    {
        return include __DIR__ . '/config/module.config.php';
    }

    /** Adds the IPTC property when the site has none, and writes into it from then on. */
    public function install(ServiceLocatorInterface $services)
    {
        $api = $services->get('Omeka\ApiManager');
        if (!$api->search('vocabularies', ['namespace_uri' => self::NAMESPACE_URI])->getContent()) {
            $api->create('vocabularies', [
                'o:namespace_uri' => self::NAMESPACE_URI,
                'o:prefix' => 'Iptc4xmpExt',
                'o:label' => 'IPTC Photo Metadata Extension',
                'o:comment' => 'The part of the IPTC Photo Metadata Standard that says how a picture was made.',
                'o:property' => [[
                    'o:local_name' => 'DigitalSourceType',
                    'o:label' => 'Digital Source Type',
                    'o:comment' => 'The type of the source of this digital image.',
                ]],
            ]);
        }

        $properties = $api->search('properties', [
            'vocabulary_namespace_uri' => self::NAMESPACE_URI,
            'local_name' => 'DigitalSourceType',
        ])->getContent();
        if ($properties) {
            $services->get('Omeka\Settings')->set(self::PROPERTY_SETTING, $properties[0]->id());
        }
    }

    /** The property and the values in it stay: they belong to the collection. */
    public function uninstall(ServiceLocatorInterface $services)
    {
        $services->get('Omeka\Settings')->delete(self::PROPERTY_SETTING);
    }

    public function attachListeners(SharedEventManagerInterface $events)
    {
        $events->attach('*', 'media.ingest_file.pre', [$this, 'describeNewMedia']);
    }

    public function describeNewMedia(Event $event)
    {
        // Without its original, a media item is a film or a page elsewhere, and the file only its thumbnail.
        if (!$event->getParam('storeOriginal')) {
            return;
        }

        $media = $event->getTarget();
        $services = $this->getServiceLocator();
        try {
            $describer = new Describer($services);
            $type = $describer->canDescribe($media) ? SourceType::read($event->getParam('tempFile')->getTempPath()) : null;
            if ($type) {
                $request = new Request(Request::UPDATE, 'media');
                $request->setOption(['isPartial' => true, 'collectionAction' => 'append']);
                $request->setContent($describer->values($type));
                (new ValueHydrator)->hydrate($request, $media, $services->get('Omeka\ApiAdapterManager')->get('media'));
            }
        } catch (\Throwable $error) {
            // A picture that cannot be read must not stop the upload.
            $services->get('Omeka\Logger')->err("Digital Source Type: $error");
        }
    }

    public function getConfigForm(PhpRenderer $view)
    {
        $services = $this->getServiceLocator();
        $form = $services->get('FormElementManager')->get(ConfigForm::class);
        $form->setData([
            self::PROPERTY_SETTING => $services->get('Omeka\Settings')->get(self::PROPERTY_SETTING),
        ]);

        return $view->formCollection($form, false);
    }

    public function handleConfigForm(AbstractController $controller)
    {
        $services = $this->getServiceLocator();
        $form = $services->get('FormElementManager')->get(ConfigForm::class);
        $form->setData($controller->params()->fromPost());
        if (!$form->isValid()) {
            $controller->messenger()->addFormErrors($form);
            return false;
        }

        $data = $form->getData();
        $services->get('Omeka\Settings')->set(self::PROPERTY_SETTING, (int) $data[self::PROPERTY_SETTING]);
        if ($data[ConfigForm::READ_EXISTING]) {
            $services->get('Omeka\Job\Dispatcher')->dispatch(ReadExisting::class);
            $controller->messenger()->addSuccess('Your pictures are being read. The page "Jobs" shows when this is done.'); // @translate
        }

        return true;
    }
}
