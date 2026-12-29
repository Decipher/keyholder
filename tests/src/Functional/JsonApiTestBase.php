<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Functional;

use Drupal\Component\Serialization\Json;
use Drupal\FunctionalTests\Core\Recipe\RecipeTestTrait;
use Drupal\node\NodeInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\UserInterface;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\ResponseInterface;

/**
 * Talks to the sample club over HTTP, as any frontend would.
 */
abstract class JsonApiTestBase extends BrowserTestBase {

  use RecipeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['basic_auth'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->applyRecipe(dirname(__DIR__, 3) . '/recipes/keyholder_demo');
  }

  /**
   * Starts a request, as a visitor or as somebody from the sample club.
   *
   * @param string $method
   *   The HTTP method.
   * @param string $path
   *   The path after "/jsonapi/".
   * @param string|null $as
   *   A user name, or NULL for a visitor.
   * @param array<string, mixed> $data
   *   What to send, or an empty array.
   * @param array<string, mixed> $query
   *   The query.
   */
  protected function start(string $method, string $path, ?string $as = NULL, array $data = [], array $query = []): PromiseInterface {
    return $this->getHttpClient()->requestAsync($method, $this->buildUrl('jsonapi/' . $path, ['query' => $query]), array_filter([
      RequestOptions::HTTP_ERRORS => FALSE,
      RequestOptions::HEADERS => [
        'Accept' => 'application/vnd.api+json',
        'Content-Type' => 'application/vnd.api+json',
      ],
      RequestOptions::AUTH => $as === NULL ? NULL : [$as, 'quillbrook'],
      RequestOptions::BODY => $data === [] ? NULL : Json::encode(['data' => $data]),
    ], fn (mixed $option): bool => $option !== NULL));
  }

  /**
   * Makes a request and waits for its answer.
   *
   * @return array{0: int, 1: array<string, mixed>}
   *   The status and the document.
   */
  protected function call(string $method, string $path, ?string $as = NULL, array $data = [], array $query = []): array {
    return $this->answer($this->start($method, $path, $as, $data, $query)->wait());
  }

  /**
   * Reads an answer.
   *
   * @return array{0: int, 1: array<string, mixed>}
   *   The status and the document.
   */
  protected function answer(ResponseInterface $response): array {
    return [$response->getStatusCode(), (array) Json::decode((string) $response->getBody())];
  }

  /**
   * Asks for a thing.
   *
   * @return array{0: int, 1: array<string, mixed>}
   *   The status and the document.
   */
  protected function ask(string $as, string $thing, string $start, string $end, array $attributes = [], ?string $for = NULL): array {
    $data = $this->request($thing, $start, $end);
    $data['attributes'] += $attributes;
    if ($for !== NULL) {
      $data['relationships']['uid'] = $this->owner($for);
    }
    return $this->call('POST', 'node/keyholder_booking', $as, $data);
  }

  /**
   * What to send to ask for a thing.
   *
   * @return array<string, mixed>
   *   The resource.
   */
  protected function request(string $thing, string $start, string $end): array {
    $things = [['type' => 'node--keyholder_thing', 'id' => $this->node('keyholder_thing', $thing)->uuid()]];
    return [
      'type' => 'node--keyholder_booking',
      'attributes' => [
        'keyholder_start' => $start,
        'keyholder_end' => $end,
        'keyholder_people' => 2,
      ],
      'relationships' => [
        'keyholder_things' => ['data' => $things],
      ],
    ];
  }

  /**
   * What to send to say whose a booking is.
   *
   * @return array<string, mixed>
   *   The relationship.
   */
  protected function owner(string $name): array {
    return ['data' => ['type' => 'user--user', 'id' => $this->user($name)->uuid()]];
  }

  /**
   * Changes a booking.
   *
   * @return array{0: int, 1: array<string, mixed>}
   *   The status and the document.
   */
  protected function patch(string $id, string $as, array $attributes): array {
    return $this->call('PATCH', 'node/keyholder_booking/' . $id, $as, $this->change($id, $attributes));
  }

  /**
   * What to send to change a booking.
   *
   * @return array<string, mixed>
   *   The resource.
   */
  protected function change(string $id, array $attributes): array {
    return ['type' => 'node--keyholder_booking', 'id' => $id, 'attributes' => $attributes];
  }

  /**
   * Finds a node by its title.
   */
  protected function node(string $type, string $title): NodeInterface {
    $nodes = $this->container->get('entity_type.manager')->getStorage('node')->loadByProperties([
      'type' => $type,
      'title' => $title,
    ]);
    $node = reset($nodes);
    $this->assertInstanceOf(NodeInterface::class, $node);
    return $node;
  }

  /**
   * Finds somebody from the sample club.
   */
  protected function user(string $name): UserInterface {
    $users = $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['name' => $name]);
    $user = reset($users);
    $this->assertInstanceOf(UserInterface::class, $user);
    return $user;
  }

}
