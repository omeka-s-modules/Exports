<?php
namespace Exports\Api\Adapter;

use Doctrine\ORM\QueryBuilder;
use Omeka\Api\Adapter\AbstractEntityAdapter;
use Omeka\Api\Request;
use Omeka\Stdlib\ErrorStore;
use Omeka\Entity\EntityInterface;
use Exports\Api\Representation\ExportRepresentation;
use Exports\Entity\ExportsExport;

class ExportAdapter extends AbstractEntityAdapter
{
    protected $sortFields = [
        'label' => 'label',
        'exporter_name' => 'exporterName',
    ];

    public function getResourceName()
    {
        return 'exports_exports';
    }

    public function getRepresentationClass()
    {
        return ExportRepresentation::class;
    }

    public function getEntityClass()
    {
        return ExportsExport::class;
    }

    public function buildQuery(QueryBuilder $qb, array $query)
    {
        // Users who may not view all exports get only the ones they own. This
        // matches the permission to read an export entity (see Module.php).
        $services = $this->getServiceLocator();
        $acl = $services->get('Omeka\Acl');
        if (!$acl->userIsAllowed(ExportsExport::class, 'view-all')) {
            $identity = $services->get('Omeka\AuthenticationService')->getIdentity();
            $qb->andWhere($qb->expr()->eq(
                'omeka_root.owner',
                $this->createNamedParameter($qb, $identity)
            ));
        }
    }

    public function validateRequest(Request $request, ErrorStore $errorStore)
    {
        if (Request::UPDATE === $request->getOperation()) {
            $errorStore->addError('o-module-exports', 'Cannot update an export'); // @translate
        }
        $data = $request->getContent();
        if (Request::CREATE === $request->getOperation()) {
            // This value is unalterable after creation.
            if (!isset($data['o-module-exports:exporter_name']) || !is_string($data['o-module-exports:exporter_name'])) {
                $errorStore->addError('o-module-exports:exporter_name', 'exporter name must be a string'); // @translate
            } else {
                // The name becomes part of the export's file name, so accept
                // only the name of a registered exporter.
                $exporterNames = $this->getServiceLocator()->get('Exports\ExporterManager')->getRegisteredNames();
                if (!in_array($data['o-module-exports:exporter_name'], $exporterNames, true)) {
                    $errorStore->addError('o-module-exports:exporter_name', 'exporter name must be a registered exporter'); // @translate
                }
            }
        }
        if (isset($data['o-module-exports:export_data']) && !is_array($data['o-module-exports:export_data'])) {
            $errorStore->addError('o-module-exports:export_data', 'export_data must be an array'); // @translate
        }
    }

    public function hydrate(Request $request, EntityInterface $entity, ErrorStore $errorStore)
    {
        $this->hydrateOwner($request, $entity);
        if (Request::CREATE === $request->getOperation()) {
            $exporterName = $request->getValue('o-module-exports:exporter_name');
            $entity->setExporterName($exporterName);
            // The export name is a union of the exporter name, the timestamp (to
            // ensure uniqueness and consistent file sorting), and a random string
            // (to further ensure uniqueness). The random string is long because
            // the name is also the export's download URL, which must not be
            // guessable. Set it now so it exists before the export job runs.
            $entity->setName(sprintf('%s_%s_%s', $exporterName, time(), bin2hex(random_bytes(16))));
        }
        if ($this->shouldHydrate($request, 'o:label')) {
            $entity->setLabel($request->getValue('o:label'));
        }
        if ($this->shouldHydrate($request, 'o-module-exports:export_data')) {
            $entity->setData($request->getValue('o-module-exports:export_data'));
        }
    }

    public function validateEntity(EntityInterface $entity, ErrorStore $errorStore)
    {
        if (!is_string($entity->getExporterName())) {
            $errorStore->addError('o-module-exports:exporter_name', 'An export must have an export name'); // @translate
        }
        if (!is_string($entity->getLabel())) {
            $errorStore->addError('o:label', 'An export must have a label'); // @translate
        }
    }
}
