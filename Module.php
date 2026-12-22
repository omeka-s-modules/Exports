<?php
namespace Exports;

use Exports\Api\Adapter\ExportAdapter;
use Exports\Form\ModuleConfigForm;
use Exports\Job\ExportJob;
use Laminas\EventManager\Event;
use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\Mvc\Controller\AbstractController;
use Laminas\Mvc\MvcEvent;
use Laminas\ServiceManager\ServiceLocatorInterface;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Permissions\Assertion\OwnsEntityAssertion;
use Omeka\Module\AbstractModule;
use Omeka\Permissions\Acl;

class Module extends AbstractModule
{
    public function getConfig()
    {
        return include sprintf('%s/config/module.config.php', __DIR__);
    }

    public function onBootstrap(MvcEvent $event)
    {
        parent::onBootstrap($event);
        $this->addAclRules();
    }

    public function install(ServiceLocatorInterface $services)
    {
        $sql = <<<'SQL'
CREATE TABLE exports_export (id INT UNSIGNED AUTO_INCREMENT NOT NULL, owner_id INT DEFAULT NULL, job_id INT DEFAULT NULL, exporter_name VARCHAR(255) NOT NULL, name VARCHAR(255) DEFAULT NULL, `label` VARCHAR(255) NOT NULL, data LONGTEXT NOT NULL COMMENT '(DC2Type:json)', created DATETIME NOT NULL, INDEX IDX_85ABAB067E3C61F9 (owner_id), INDEX IDX_85ABAB06BE04EA9 (job_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB;
ALTER TABLE exports_export ADD CONSTRAINT FK_85ABAB067E3C61F9 FOREIGN KEY (owner_id) REFERENCES user (id) ON DELETE SET NULL;
ALTER TABLE exports_export ADD CONSTRAINT FK_85ABAB06BE04EA9 FOREIGN KEY (job_id) REFERENCES job (id) ON DELETE SET NULL;
SQL;
        $conn = $services->get('Omeka\Connection');
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=0;');
        $conn->executeStatement($sql);
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=1;');

    }

    public function uninstall(ServiceLocatorInterface $services)
    {
        $conn = $services->get('Omeka\Connection');
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=0;');
        $conn->executeStatement('DROP TABLE IF EXISTS exports_export;');
        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=1;');
    }

    public function getConfigForm(PhpRenderer $view)
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        $form = $services->get('FormElementManager')->get(ModuleConfigForm::class);
        $form->setData([
            'exports_directory_path' => $settings->get('exports_directory_path'),
        ]);
        return $view->partial('common/exports-config-form', ['form' => $form]);
    }

    public function handleConfigForm(AbstractController $controller)
    {
        $services = $this->getServiceLocator();
        $settings = $services->get('Omeka\Settings');
        $form = $services->get('FormElementManager')->get(ModuleConfigForm::class);
        $form->setData($controller->params()->fromPost());
        if ($form->isValid()) {
            $formData = $form->getData();
            $settings->set('exports_directory_path', $formData['exports_directory_path']);
            return true;
        }
        $controller->messenger()->addErrors($form->getMessages());
        return false;
    }

    public function attachListeners(SharedEventManagerInterface $sharedEventManager)
    {
        /*
         * Dispatch the export job after the export is created.
         */
        $sharedEventManager->attach(
            ExportAdapter::class,
            'api.create.post',
            function (Event $event) {
                $services = $this->getServiceLocator();
                $dispatcher = $services->get('Omeka\Job\Dispatcher');
                $entityManager = $services->get('Omeka\EntityManager');
                $exportEntity = $event->getParam('response')->getContent();

                $exportJob = $dispatcher->dispatch(
                    ExportJob::class,
                    ['export_id' => $exportEntity->getId()]
                );
                $exportEntity->setJob($exportJob);
                $entityManager->flush();
            }
        );
    }

    /**
     * Add ACL rules.
     */
    public function addAclRules()
    {
        $acl = $this->getServiceLocator()->get('Omeka\Acl');
        // Give all roles permission to access all index controller actions.
        $acl->allow(
            null,
            'Exports\Controller\Admin\Index'
        );
        // Give all logged-in roles permission to perform search and read
        // operations on the Export API adapter. (Admin roles are already allowed
        // everything.)
        $acl->allow(
            [
                Acl::ROLE_EDITOR,
                Acl::ROLE_REVIEWER,
                Acl::ROLE_AUTHOR,
                Acl::ROLE_RESEARCHER,
            ],
            'Exports\Api\Adapter\ExportAdapter',
            ['search', 'read']
        );
        // Give all but the researcher role permission to perform create and
        // delete operations on the Export API adapter.
        $acl->allow(
            [
                Acl::ROLE_EDITOR,
                Acl::ROLE_REVIEWER,
                Acl::ROLE_AUTHOR,
            ],
            'Exports\Api\Adapter\ExportAdapter',
            ['create', 'delete']
        );
        // Give all logged-in roles permission to read export entities they own.
        // An export holds what its owner could see, private resources included,
        // so it is not shared with other users. (Admin roles are already allowed
        // everything.)
        $acl->allow(
            [
                Acl::ROLE_EDITOR,
                Acl::ROLE_REVIEWER,
                Acl::ROLE_AUTHOR,
                Acl::ROLE_RESEARCHER,
            ],
            'Exports\Entity\ExportsExport',
            'read',
            new OwnsEntityAssertion
        );
        // Give all roles permission to delete export entities they own.
        $acl->allow(
            null,
            'Exports\Entity\ExportsExport',
            'delete',
            new OwnsEntityAssertion
        );
        // Give all but the researcher role permission to create export entities.
        $acl->allow(
            [
                Acl::ROLE_EDITOR,
                Acl::ROLE_REVIEWER,
                Acl::ROLE_AUTHOR,
            ],
            'Exports\Entity\ExportsExport',
            'create'
        );
    }

    /**
     * Is the exports directory path valid?
     */
    public static function exportsDirectoryPathIsValid(string $exportsDirectoryPath)
    {
        return (is_dir($exportsDirectoryPath) && is_writable($exportsDirectoryPath));
    }
}
