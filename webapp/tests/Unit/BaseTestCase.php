<?php declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Role;
use App\Entity\User;
use App\Entity\Configuration;
use App\Service\ConfigurationService;
use App\Service\DOMJudgeService;
use Doctrine\Common\DataFixtures\Executor\ORMExecutor;
use Doctrine\Common\DataFixtures\FixtureInterface;
use Doctrine\Common\DataFixtures\Loader;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use ReflectionClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Link;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\PropertyAccess\PropertyAccess;
use ZipArchive;

/**
 * This abstract class can be used to have default functionality to test cases.
 *
 * @package App\Tests
 */
abstract class BaseTestCase extends WebTestCase
{
    protected KernelBrowser $client;

    /** @var string[] */
    protected array        $roles           = [];
    protected ?ORMExecutor $fixtureExecutor = null;
    /** @var string[] */
    protected static array $fixtures = [];

    /** @var class-string|null */
    protected ?string $entityClass = null;

    protected function setUp(): void
    {
        // Reset the kernel to make sure we have a clean slate.
        self::ensureKernelShutdown();

        // Create a client to communicate with the application.
        $this->client = self::createClient();
        $this->client->disableReboot();

        // Log in if we have any roles.
        if (!empty($this->roles)) {
            $this->logIn();
        }

        if (!empty(static::$fixtures)) {
            $this->loadFixtures(static::$fixtures);
        }
    }

    /**
     * Load the given fixtures.
     */
    protected function loadFixtures(array $fixtures): void
    {
        if ($this->fixtureExecutor === null) {
            $this->fixtureExecutor = new ORMExecutor(static::getContainer()->get(EntityManagerInterface::class));
        }

        // Use the Symfony fixture loader so the fixtures can be autowired as a service
        $loader = static::getContainer()->get('doctrine.fixtures.loader');
        // Use reflection on the base class to clear the enabled fixtures, so we can only add what we want
        $loaderReflection = new ReflectionClass(Loader::class);
        $loaderReflection->getProperty('fixtures')->setValue($loader, []);
        foreach ($fixtures as $fixture) {
            if (!is_subclass_of($fixture, FixtureInterface::class)) {
                throw new Exception(sprintf('%s is not a fixture', $fixture));
            }
            $loader->addFixture(new $fixture());
        }

        $this->fixtureExecutor->execute($loader->getFixtures(), true);
    }

    /**
     * Load the given fixture.
     */
    protected function loadFixture(string $fixture): void
    {
        $this->loadFixtures([$fixture]);
    }

    /**
     * Resolve any references in the given ID.
     * @param class-string|null $class
     */
    protected function resolveReference(int|string $id, ?string $class = null, bool $preferExternalId = false): int|string
    {
        // If the object ID contains a :, it is a reference to a fixture item, so get it.
        if (is_string($id) && str_contains($id, ':')) {
            /** @var object $referenceObject */
            $referenceObject = $this->fixtureExecutor->getReferenceRepository()->getReference($id, $class ?? $this->entityClass);
            if ($preferExternalId && method_exists($referenceObject, 'getExternalid')) {
                return $referenceObject->getExternalid();
            }
            $metadata = static::getContainer()->get(EntityManagerInterface::class)->getClassMetadata($referenceObject::class);
            $propertyAccessor = PropertyAccess::createPropertyAccessor();
            return $propertyAccessor->getValue($referenceObject, $metadata->getSingleIdentifierColumnName());
        }

        return $id;
    }

    protected function loginHelper(
        string $username,
        string $password,
        string $redirectPage,
        int $responseCode
    ): KernelBrowser {
        $crawler = $this->client->request('GET', '/login');

        // Load login page.
        $response = $this->client->getResponse();
        $message = var_export($response, true);
        self::assertEquals(200, $response->getStatusCode(), $message);

        // Submit form.
        $button = $crawler->selectButton('Sign in');
        $form = $button->form(['_username' => $username, '_password' => $password]);
        $this->client->followRedirects();
        $this->client->submit($form);
        $response = $this->client->getResponse();
        $this->client->followRedirects(false);

        // Check redirect to $redirectPage.
        $message = var_export($response, true);
        self::assertEquals($responseCode, $response->getStatusCode(),
            $message);
        self::assertEquals($redirectPage,
            $this->client->getRequest()->getUri(), $message);

        return $this->client;
    }

    /**
     * Log in a user with the roles defined in $roles.
     *
     * Note that this will change the roles of the user in the database, so if
     * you assume specific roles on a user, make sure to set them using setupUser().
     *
     * @see https://symfony.com/doc/current/testing/http_authentication.html#creating-the-authentication-token
     */
    protected function logIn(): void
    {
        $this->client->loginUser($this->setupUser(), 'domjudge');
    }

    /**
     * Log out a user.
     *
     * This is needed when you set $roles but have a test that should be used
     * while being logged out.
     */
    protected function logOut(): void
    {
        if ($this->client->getContainer()->has('session.factory')) {
            $session = $this->client->getContainer()->get('session.factory')->createSession();
        } else {
            $session = $this->client->getContainer()->get('session');
        }
        $this->client->getCookieJar()->expire($session->getName());
    }

    /**
     * Set up the demo user with the roles given in $roles.
     */
    protected function setupUser(): User
    {
        $em = $this->client->getContainer()->get('doctrine.orm.entity_manager');
        $user = $em->getRepository(User::class)->findOneBy(['username' => 'demo']);
        if ($user === null) {
            throw new Exception("No user 'demo' found, are you using the correct database?");
        }
        // Clear all user roles, so we can set them specifically to what we want.
        foreach ($user->getUserRoles() as $role) {
            $user->removeUserRole($role);
        }
        // Now add the roles.
        foreach ($this->roles as $role) {
            $user->addUserRole($em->getRepository(Role::class)->findOneBy(['dj_role' => $role]));
        }
        $em->flush();

        return $user;
    }

    /**
     * Run the given callback while temporarily changing the given configuration setting.
     */
    protected function withChangedConfiguration(
        string $configKey,
        mixed $configValue,
        callable $callback
    ): void {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $configService = self::getContainer()->get(ConfigurationService::class);

        // Validate the value against the config specification.
        $specs = $configService->getConfigSpecification();
        $errors = [];
        if (isset($specs[$configKey]) && isset($specs[$configKey]->regex)) {
            if (preg_match($specs[$configKey]->regex, (string)$configValue) === 0) {
                $errors[$configKey] = $specs[$configKey]->errorMessage ?? 'This is not a valid value';
            }
        }

        // Find or create the configuration entity for this key.
        $option = $em->getRepository(Configuration::class)->findOneBy(['name' => $configKey]);
        if ($option === null) {
            $option = new Configuration();
            $option->setName($configKey);
            $em->persist($option);
        }
        $oldValue = $option->getValue();

        // Only apply the change if validation passed.
        if (empty($errors)) {
            $option->setValue($configValue);
            $em->flush();
        }

        // Clear the cached DB values so the new value is picked up.
        $reflection = new ReflectionClass($configService);
        $cacheProperty = $reflection->getProperty('dbConfigCache');
        $cacheProperty->setValue($configService, null);

        try {
            $callback($errors);
        } finally {
            // Re-fetch the entity manager and config in case the kernel rebooted.
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $configService = self::getContainer()->get(ConfigurationService::class);
            $reflection = new ReflectionClass($configService);
            $cacheProperty = $reflection->getProperty('dbConfigCache');

            // Restore the old value.
            $option = $em->getRepository(Configuration::class)->findOneBy(['name' => $configKey]);
            if ($option !== null) {
                if ($oldValue === null) {
                    $em->remove($option);
                } else {
                    $option->setValue($oldValue);
                }
                $em->flush();
            }
            $cacheProperty->setValue($configService, null);
        }
    }

    protected function verifyPageResponse(
        string $method,
        string $uri,
        int $status,
        ?string $responseUrl = null,
        bool $ajax = false
    ): void {
        if ($ajax) {
            $this->client->xmlHttpRequest($method, $uri);
        } else {
            $this->client->request($method, $uri);
        }
        $response = $this->client->getResponse();
        $message = var_export($response, true);
        self::assertEquals($status, $response->getStatusCode(), $message . "\nURI = $uri");
        if ($responseUrl !== null) {
            self::assertInstanceOf(RedirectResponse::class, $response);
            self::assertEquals($responseUrl, $response->getTargetUrl(), $message);
        }
    }

    protected function getCurrentCrawler(): Crawler
    {
        return $this->client->getCrawler();
    }

    protected function verifyLinkToURL(string $linkName, string $url): Link
    {
        $link = $this->getCurrentCrawler()->selectLink($linkName)->link();
        $message = var_export($link, true);
        self::assertEquals($url, $link->getUri(), $message);

        return $link;
    }

    protected function verifyRedirectToURL(string $url): void
    {
        $crawler = $this->client->followRedirect();
        self::assertEquals($url, $crawler->getUri());
    }

    /**
     * Resolve the entity ID for the given class if not running in local mode.
     */
    protected function resolveEntityId(string $class, ?string $id): ?string
    {
        if ($id !== null) {
            $entity = static::getContainer()->get(EntityManagerInterface::class)->getRepository($class)->find($id);
            // If we can't find the entity, assume we use an invalid one.
            if ($entity === null) {
                return $id;
            }
            return $entity->getExternalid();
        }

        return $id;
    }

    /**
     * Given a zipfile in string format, unzip it and return contents as
     * a key-value array.
     */
    protected function unzipString(string $content): array
    {
        $zip = new ZipArchive();
        $tempFilename = tempnam(static::getContainer()->get(DOMJudgeService::class)->getDomjudgeTmpDir(), "domjudge-test-");
        file_put_contents($tempFilename, $content);

        $zip->open($tempFilename);
        $return = [];
        for ($i = 0; $i < $zip->count(); ++$i) {
            $return[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();

        unlink($tempFilename);
        return $return;
    }

    protected function removeTestContainer(): void
    {
        self::ensureKernelShutdown();
        // The container file name depends on whether the kernel runs in debug mode.
        foreach (glob(__DIR__ . '/../../var/cache/test/App_KernelTest*Container.php') as $container) {
            unlink($container);
        }
        self::bootKernel();
    }

    protected static function getShadowModeLoops(): array
    {
        $shadowModes = [];
        if (array_key_exists('CRAWL_SHADOW_MODE', getenv())) {
            $shadowModes = explode(',', getenv('CRAWL_SHADOW_MODE'));
        } elseif (!array_key_exists('CRAWL_ALL', getenv())) {
            $shadowModes = [0];
        }
        return ['shadowModes' => $shadowModes];
    }

    protected function setupShadowMode(bool $shadowMode): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $dj = self::getContainer()->get(DOMJudgeService::class);
        $contest = $dj->getCurrentContest();
        if ($contest) {
            $contest->setExternalSourceEnabled($shadowMode);
            $em->flush();
        }
    }

    protected function checkStatusAndFollowRedirect(): Crawler
    {
        static::assertLessThan(
            400, $this->client->getInternalResponse()->getStatusCode(),
            $this->client->getInternalResponse()->getContent()
        );
        return $this->client->followRedirect();
    }
}
