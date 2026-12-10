<?php

namespace EvoSaasDemo\Tests;

use PHPUnit\Framework\TestCase;

/** The seed script cannot be loaded here (it boots EVO); its e2e wiring is checked in source. */
final class SeedE2eTest extends TestCase
{
    private string $seed;

    protected function setUp(): void
    {
        $this->seed = (string) file_get_contents(__DIR__ . '/../../../seed/seed.php');
    }

    private function body(string $function): string
    {
        self::assertSame(1, preg_match('~\nfunction ' . $function . '\(.*?\n}\n~s', $this->seed, $m), "function $function");
        return $m[0];
    }

    public function testE2eChecksUseBuyersMadeForTheRun(): void
    {
        $e2e = $this->body('e2e');
        self::assertStringContainsString("e2eBuyer(\"e2e-free-\$run\", 'free')", $e2e);
        self::assertStringContainsString("e2eBuyer(\"e2e-silver-\$run\", 'silver')", $e2e);
        self::assertDoesNotMatchRegularExpression("~reader\('(jana|silvia|gustav)'\)|'reader' => '~", $e2e);
    }

    public function testE2eBuyersJoinTheTrustedGroupInTheSeed(): void
    {
        self::assertStringContainsString('TestUsers::E2E_GROUP', $this->body('stepE2eReader'));
    }

    public function testSeedReconcilesExistingOrdersAfterTheStore(): void
    {
        self::assertMatchesRegularExpression("~step\('payment-methods'\);\s+step\('reconcile'\);~", $this->seed);
        self::assertStringContainsString('PurchaseReconciler', $this->body('stepReconcile'));
    }

    public function testVerifyAllowsJanaToOwnTheCourse(): void
    {
        $demo = (string) file_get_contents(__DIR__ . '/../../../../bin/demo.sh');
        self::assertStringContainsString("'has-group' => stepHasGroup(", $this->seed);
        self::assertStringContainsString('seed has-group', $demo);
        self::assertDoesNotMatchRegularExpression('~expect_locked_lesson "jana[^"]*" "\$\(fetch "\$site\$lesson" -b "\$jar"\)"~', $demo);
    }
}
