<?php

namespace Elcreator\aDolibarr\Sync;

use Elcreator\aDolibarr\Dolibarr\DolibarrClient;
use Elcreator\aDolibarr\Dolibarr\DolibarrException;
use Elcreator\aDolibarr\Dolibarr\Sqlfilter;
use Elcreator\aFina\Commerce\CustomerSnapshot;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationState;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\Recovery;
use Elcreator\aFina\Operations\RecoveryStrategy;
use Elcreator\aFina\References\ExternalIdentity;
use Elcreator\aFina\References\ExternalReferenceRepository;
use Elcreator\aFina\References\ReferenceBinding;

/**
 * Customer to thirdparty: an existing reference wins, otherwise the thirdparty
 * is created through the operation runner.
 *
 * Identity never derives from an email: registered users are keyed by user id,
 * guests by the opaque token the commerce source issued, and the Dolibarr
 * `ref_ext` of a guest is an HMAC of that token. An existing thirdparty is
 * adopted by email only when `matchByEmail` is on, and only if exactly one
 * unclaimed thirdparty matches; anything else is a failure item.
 */
final class CustomerSync
{
    public const SCOPE = 'erp.customer.write';

    public function __construct(
        private DolibarrClient $client,
        private ExternalReferenceRepository $references,
        private OperationRunner $runner,
        private SyncScope $scope,
        private string $hmacKey,
        private bool $matchByEmail = false,
    ) {
        if ($hmacKey === '') {
            throw new \InvalidArgumentException('A guest identifier needs a non-empty HMAC key.');
        }
    }

    /**
     * @param string|null $country ISO 3166-1 alpha-2; used only when the thirdparty is created
     * @return int the Dolibarr thirdparty id
     * @throws SyncFailure
     */
    public function resolve(CustomerSnapshot $customer, ?string $country = null): int
    {
        [$localType, $localId, $short] = $this->identity($customer);
        $local = $this->scope->reference('customer', $localType, $localId);

        $existing = $this->references->find($local);

        if ($existing !== null) {
            return (int) $existing->externalId;
        }

        $refExt = "evo:{$this->scope->site}:" . ($localType === 'guest' ? 'guest:' : 'user:') . $short;
        $email = trim($customer->email);

        if ($this->matchByEmail && $email !== '') {
            $adopted = $this->matchExisting($email, $local->localType, $local->localId);

            if ($adopted !== null) {
                $this->references->attach(new ReferenceBinding($local, (string) $adopted, ['ref_ext' => $refExt, 'adopted' => true]));

                return $adopted;
            }
        }

        $id = $this->create($customer, $country, $refExt, ($localType === 'guest' ? 'g-' : 'u-') . $short);
        $this->references->attach(new ReferenceBinding($local, (string) $id, ['ref_ext' => $refExt]));

        return $id;
    }

    /** @return array{string, string, string} local type, local id, short id used in keys */
    private function identity(CustomerSnapshot $customer): array
    {
        if ($customer->localId !== null && $customer->localId !== '') {
            return ['evo_user', $customer->localId, $customer->localId];
        }

        if ($customer->guestIdentity === null || $customer->guestIdentity === '') {
            throw new SyncFailure('CUSTOMER_IDENTITY_MISSING', 'The customer has neither a user id nor a guest identity.');
        }

        return ['guest', $customer->guestIdentity, substr(hash_hmac('sha256', $customer->guestIdentity, $this->hmacKey), 0, 24)];
    }

    /** The one unclaimed thirdparty with this email, or null when there is none. */
    private function matchExisting(string $email, string $localType, string $localId): ?int
    {
        try {
            $rows = $this->client->get('thirdparties', [
                'sqlfilters' => Sqlfilter::criterion('t.email', '=', $email),
                'limit' => 2,
            ])->data;
        } catch (DolibarrException $e) {
            if ($e->errorCode !== 'NOT_FOUND') {
                throw $e;
            }
            $rows = [];
        } catch (\InvalidArgumentException) {
            return null; // an email the filter cannot express is never matched
        }

        $rows = is_array($rows) ? array_values($rows) : [];

        if (count($rows) === 0) {
            return null;
        }

        if (count($rows) > 1) {
            throw new SyncFailure('CUSTOMER_AMBIGUOUS', 'Several Dolibarr thirdparties share this email; none was linked.');
        }

        $id = (int) $rows[0]['id'];

        foreach ($this->references->reverse(new ExternalIdentity('dolibarr', 'customer', (string) $id, $this->scope->connectionId, $this->scope->environment)) as $claim) {
            if ($claim->local->localType !== $localType || $claim->local->localId !== $localId) {
                throw new SyncFailure('CUSTOMER_AMBIGUOUS', 'The matching Dolibarr thirdparty is already linked to another customer.');
            }
        }

        return $id;
    }

    private function create(CustomerSnapshot $customer, ?string $country, string $refExt, string $key): int
    {
        // Only what fulfilment and VAT need; the address comes with the order's shipping contact.
        $body = array_filter([
            'name' => trim($customer->name) !== '' ? trim($customer->name) : 'Web customer',
            'email' => trim($customer->email),
            'phone' => trim($customer->phone),
            // Dolibarr looks up its own country id by this code and leaves the country empty when it has none.
            'country_code' => (string) $country,
            'client' => 1,
            'ref_ext' => $refExt,
        ], static fn ($v) => $v !== '');

        $request = new OperationRequest(
            idempotencyKey: "adolibarr/{$this->scope->connectionId}/thirdparty/create/{$key}",
            class: OperationClass::NORMAL_WRITE,
            body: ['ref_ext' => $refExt], // the contact data may change between attempts
            scope: self::SCOPE,
            connectionId: $this->scope->connectionId,
            environment: $this->scope->environment,
            target: "customer:{$key}",
            recovery: RecoveryStrategy::QUERY,
        );

        $failure = null;
        $outage = null;
        $result = $this->runner->run(
            $request,
            function (OperationContext $context) use ($body, &$failure, &$outage): array {
                try {
                    return ['id' => (int) $this->client->request('POST', 'thirdparties', [], $body)->data];
                } catch (DolibarrException $e) {
                    // A definite refusal stays pending, so the step runs again once the operator fixed the cause.
                    if (in_array($e->errorCode, ['CONNECTION_UNREACHABLE', 'RATE_LIMITED', 'VALIDATION', 'AUTH_INVALID', 'PERMISSION_DENIED'], true)) {
                        $failure = $e;

                        throw new OperationNotSentException($e->getMessage(), 0, $e);
                    }

                    $outage = $e->serviceDown() ? $e : $outage;

                    throw $e; // outcome unknown: the runner records it for recovery
                }
            },
            function (OperationContext $context) use ($refExt, &$outage): Recovery {
                return $this->recover($refExt, $outage);
            },
        );

        if ($result->succeeded() && isset($result->result['id'])) {
            return (int) $result->result['id'];
        }

        if ($failure !== null && $result->state === OperationState::PENDING) {
            throw SyncFailure::fromDolibarr($failure, in_array($failure->errorCode, ['CONNECTION_UNREACHABLE', 'RATE_LIMITED'], true));
        }

        if ($result->needsRecovery() || $result->retryable()) {
            throw SyncFailure::unknown('The thirdparty creation', $outage);
        }

        throw new SyncFailure('OPERATION_FAILED', 'Dolibarr rejected the thirdparty creation.');
    }

    /** Asks Dolibarr whether the thirdparty with this natural key exists; $outage keeps an outage met on the way. */
    private function recover(string $refExt, ?DolibarrException &$outage): Recovery
    {
        try {
            $rows = $this->client->get('thirdparties', ['sqlfilters' => Sqlfilter::criterion('t.ref_ext', '=', $refExt), 'limit' => 2])->data;
        } catch (DolibarrException $e) {
            if ($e->errorCode !== 'NOT_FOUND') {
                $outage = $e->serviceDown() ? $e : $outage;

                return Recovery::inconclusive($e->errorCode);
            }
            $rows = [];
        }

        $rows = is_array($rows) ? array_values($rows) : [];

        return match (count($rows)) {
            0 => Recovery::absent(),
            1 => Recovery::found(['id' => (int) $rows[0]['id']]),
            default => Recovery::inconclusive('several thirdparties share the ref_ext'),
        };
    }
}
