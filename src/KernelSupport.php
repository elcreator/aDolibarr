<?php

namespace Elcreator\aDolibarr;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Delivery\DeliveryFilter;
use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\DeliveryQueries;
use Elcreator\aFina\Finance\Payments\PaymentQueries;
use Elcreator\aFina\Reconciliation\Reconciliation;
use Elcreator\aFina\Reconciliation\ReconciliationPoller;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Illuminate\Contracts\Container\Container;

/**
 * Whether the installed aFina has the kernel APIs aDolibarr calls. Composer cannot tell for a checkout (`dev-main`), so
 * an older aFina is found here and said so, instead of failing on the first missing call.
 */
final class KernelSupport
{
    /** The oldest aFina aDolibarr works with. */
    public const MINIMUM = 'aFina 0.1.81 or later';

    /** Class, method (null: the class alone) and, optionally, a parameter the method must take. */
    public const REQUIRED = [
        [ConnectionRepository::class, 'installed'],
        [DeliveryQueries::class, 'list'],
        [DeliveryQueries::class, 'statusOf'],
        [DeliveryQueries::class, 'pause'],
        [DeliveryFilter::class, null],
        [PaymentQueries::class, 'forOrder'],
        [ExternalReferenceRepository::class, 'reverseMany'],
        [DeliveryOutcome::class, 'park', 'remedy'],
        [Reconciliation::class, 'agree', 'imported'],
        [ReconciliationPoller::class, 'recheck'],
    ];

    /** @param list<array{0: string, 1: ?string, 2?: string}> $required */
    public function __construct(private array $required = self::REQUIRED)
    {
    }

    /** The bound instance, so tests can stand in for an older aFina. */
    public static function of(Container $app): self
    {
        return $app->bound(self::class) ? $app->make(self::class) : new self();
    }

    /** @return list<string> what this aFina lacks, such as `Class::method()` or `Class::method($parameter)` */
    public function missing(): array
    {
        $missing = [];

        foreach ($this->required as $requirement) {
            [$class, $method] = $requirement;
            $parameter = $requirement[2] ?? null;

            if (!class_exists($class) && !interface_exists($class)) {
                $missing[] = $class;
            } elseif ($method !== null && !method_exists($class, $method)) {
                $missing[] = "{$class}::{$method}()";
            } elseif ($method !== null && $parameter !== null && !in_array($parameter, array_map(
                static fn (\ReflectionParameter $p) => $p->getName(), (new \ReflectionMethod($class, $method))->getParameters()), true)) {
                $missing[] = "{$class}::{$method}(\${$parameter})";
            }
        }

        return $missing;
    }

    public function supported(): bool
    {
        return $this->missing() === [];
    }

    /** One line for the log: what is missing and the aFina that has it. */
    public function message(): string
    {
        return 'aDolibarr needs ' . self::MINIMUM . '; the installed aFina lacks ' . implode(', ', $this->missing())
            . '. The Dolibarr order export is not registered until aFina is updated.';
    }
}
