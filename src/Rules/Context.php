<?php

declare(strict_types=1);

namespace Drupal\keyholder\Rules;

/**
 * Everything the rules need to know, read from storage once per check.
 *
 * The storage adapter builds this. The rules never read storage themselves,
 * so they stay pure and can be tested with plain arrays.
 */
final readonly class Context {

  /**
   * Every thing, by its id.
   *
   * @var array<string, Thing>
   */
  public array $things;

  /**
   * Creates the context for one check.
   *
   * @param Thing[] $things
   *   Every thing a check may touch, parents included.
   * @param Booking[] $bookings
   *   The waiting and confirmed bookings that may clash.
   * @param Closure[] $closures
   *   The closures that may clash.
   * @param Settings $settings
   *   The club-wide choices.
   */
  public function __construct(
    array $things,
    public array $bookings = [],
    public array $closures = [],
    public Settings $settings = new Settings(),
  ) {
    $keyed = [];
    foreach ($things as $thing) {
      $keyed[$thing->id] = $thing;
    }
    $this->things = $keyed;
  }

  /**
   * A thing's rule: a season's value, its own, its parent's, or the default.
   *
   * @param Thing $thing
   *   The thing.
   * @param string $name
   *   The rule, by its name on Thing.
   * @param string|null $on
   *   When a booking starts, "YYYY-MM-DD...". Seasons apply only with it.
   */
  public function rule(Thing $thing, string $name, ?string $on = NULL): mixed {
    $season = $on === NULL ? NULL : $this->season($thing, $on);
    if ($season instanceof Season && array_key_exists($name, $season->rules)) {
      return $season->rules[$name];
    }
    if ($thing->{$name} !== NULL) {
      return $thing->{$name};
    }
    if ($thing->parent !== NULL && isset($this->things[$thing->parent])) {
      return $this->rule($this->things[$thing->parent], $name);
    }
    return $this->settings->defaults[$name] ?? NULL;
  }

  /**
   * The season a thing is in on a date, if any. The first listed wins.
   */
  public function season(Thing $thing, string $on): ?Season {
    foreach ($this->seasons($thing) as $season) {
      if ($season->covers(Time::date($on))) {
        return $season;
      }
    }
    return NULL;
  }

  /**
   * The seasons that apply to a thing or something it is part of.
   *
   * @return Season[]
   *   The seasons, in order.
   */
  public function seasons(Thing $thing): array {
    $lineage = $this->lineage($thing);
    return array_filter($this->settings->seasons, fn (Season $s): bool => array_intersect($lineage, $s->things) !== []);
  }

  /**
   * The id of the thing at the top of a thing's family.
   */
  public function root(Thing $thing): string {
    $lineage = $this->lineage($thing);
    return $lineage[count($lineage) - 1];
  }

  /**
   * The user ids who may decide on requests for a thing.
   *
   * @return string[]
   *   User ids.
   */
  public function approvers(Thing $thing): array {
    if ($thing->approvers || $thing->parent === NULL || !isset($this->things[$thing->parent])) {
      return $thing->approvers;
    }
    return $this->approvers($this->things[$thing->parent]);
  }

  /**
   * The ids of a thing and the things above it.
   *
   * @return string[]
   *   Thing ids, its own first.
   */
  public function lineage(Thing $thing): array {
    $ids = [$thing->id];
    while ($thing->parent !== NULL && isset($this->things[$thing->parent])) {
      $thing = $this->things[$thing->parent];
      $ids[] = $thing->id;
    }
    return $ids;
  }

  /**
   * Whether two bookings want the same place at the same moment.
   *
   * A thing also takes its parts with it, so a booking of a whole lodge
   * clashes with one of its rooms. Two rooms of a lodge do not clash.
   */
  public function clash(Booking $a, Booking $b): bool {
    return Time::overlaps($a->start, $a->end, $b->start, $b->end)
      && (array_intersect($this->withParents($a), $b->things) !== [] || array_intersect($a->things, $this->withParents($b)) !== []);
  }

  /**
   * The ids of a booking's things and the things above them.
   *
   * @return string[]
   *   Thing ids.
   */
  private function withParents(Booking $booking): array {
    return array_merge(...array_map(fn (string $id): array => isset($this->things[$id]) ? $this->lineage($this->things[$id]) : [$id], $booking->things));
  }

}
