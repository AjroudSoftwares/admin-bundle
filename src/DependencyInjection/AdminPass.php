<?php

declare(strict_types=1);

namespace AjroudSoftwares\AdminBundle\DependencyInjection;

use AjroudSoftwares\AdminBundle\Attribute\AsAction;
use AjroudSoftwares\AdminBundle\Attribute\AsAdmin;
use AjroudSoftwares\AdminBundle\Config\ActionScope;
use AjroudSoftwares\AdminBundle\Resource\Admin;
use AjroudSoftwares\AdminBundle\Resource\ResourceRegistry;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Collects the services tagged "ajroud_admin.admin" (classes with #[AsAdmin], autoconfigured) and stores their
 * metadata in the ResourceRegistry definition. Reflection happens here, at compile time only.
 *
 * @internal
 */
final class AdminPass implements CompilerPassInterface
{
    public const string TAG = 'ajroud_admin.admin';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(ResourceRegistry::class)) {
            return;
        }
        $metadata = [];
        $services = [];
        foreach (array_keys($container->findTaggedServiceIds(self::TAG)) as $id) {
            $class = $container->getParameterBag()->resolveValue($container->getDefinition($id)->getClass() ?? $id);
            if (!\is_string($class) || !is_subclass_of($class, Admin::class)) {
                throw new InvalidArgumentException(\sprintf('Admin "%s" must extend %s.', $id, Admin::class));
            }
            $attribute = (new \ReflectionClass($class))->getAttributes(AsAdmin::class)[0] ?? null;
            if ($attribute === null) {
                throw new InvalidArgumentException(\sprintf('Admin "%s" needs the #[AsAdmin] attribute.', $class));
            }
            $as = $attribute->newInstance();
            $name = $as->name ?? self::kebab((new \ReflectionClass($as->entity))->getShortName());
            if (isset($metadata[$name])) {
                throw new InvalidArgumentException(\sprintf('Two admins are named "%s" (%s and %s): set a different name in #[AsAdmin].', $name, $metadata[$name]['serviceId'], $id));
            }
            $label = $as->label ?? ucfirst(str_replace('-', ' ', $name));
            $metadata[$name] = [
                'name' => $name,
                'entity' => $as->entity,
                'label' => $label,
                'singular' => $as->singular ?? $label,
                'icon' => $as->icon,
                'group' => $as->group,
                'role' => $as->role,
                'order' => $as->order,
                'serviceId' => $id,
                'actions' => self::actions($class),
            ];
            $services[$id] = new Reference($id);
        }
        uasort($metadata, static fn (array $a, array $b): int => [$a['order'], $a['label']] <=> [$b['order'], $b['label']]);

        $container->getDefinition(ResourceRegistry::class)
            ->setArgument('$metadata', array_values($metadata))
            ->setArgument('$admins', ServiceLocatorTagPass::register($container, $services));
    }

    /**
     * The #[AsAction] methods of an admin class, checked here so that a wrong signature fails at compile time.
     *
     * @param class-string $class
     *
     * @return list<array{name: string, method: string, scope: string, label: string, icon: ?string, confirm: bool, role: ?string, style: string}>
     */
    private static function actions(string $class): array
    {
        $actions = [];
        foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $attribute = $method->getAttributes(AsAction::class)[0] ?? null;
            if ($attribute === null) {
                continue;
            }
            $as = $attribute->newInstance();
            $expected = $as->scope === ActionScope::Page ? 0 : 1;
            if ($method->isStatic() || $method->getNumberOfRequiredParameters() !== $expected) {
                throw new InvalidArgumentException(\sprintf('Action %s::%s() must take %s.', $class, $method->getName(), match ($as->scope) {
                    ActionScope::Row => 'the record as its only parameter',
                    ActionScope::Batch => 'the list of selected records as its only parameter',
                    ActionScope::Page => 'no parameter',
                }));
            }
            $name = self::kebab($method->getName());
            $actions[] = [
                'name' => $name,
                'method' => $method->getName(),
                'scope' => $as->scope->value,
                'label' => $as->label ?? ucfirst(str_replace('-', ' ', $name)),
                'icon' => $as->icon,
                'confirm' => $as->confirm,
                'role' => $as->role,
                'style' => $as->style,
            ];
        }

        return $actions;
    }

    private static function kebab(string $name): string
    {
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $name));
    }
}
