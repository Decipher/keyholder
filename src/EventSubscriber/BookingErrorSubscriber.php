<?php

declare(strict_types=1);

namespace Drupal\keyholder\EventSubscriber;

use Drupal\jsonapi\Exception\UnprocessableHttpEntityException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Adds each broken rule's code and limits to JSON:API 422 errors.
 *
 * Core leaves out the violation code, but a client needs it to write its
 * own message in its own language. JSON:API does not allow extra
 * normalizers, so this notes the violations when the exception is thrown
 * and adds "code" and "meta" to the errors in the response. Core lists
 * entity violations first, then field violations, and so does this.
 */
final class BookingErrorSubscriber implements EventSubscriberInterface {

  /**
   * The violations of the request being answered, in core's error order.
   *
   * @var \Symfony\Component\Validator\ConstraintViolationInterface[]|null
   */
  private ?array $violations = NULL;

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      KernelEvents::EXCEPTION => ['onException', 100],
      KernelEvents::RESPONSE => ['onResponse', -100],
    ];
  }

  /**
   * Notes the violations behind a refused save.
   */
  public function onException(ExceptionEvent $event): void {
    $exception = $event->getThrowable();
    if (!$exception instanceof UnprocessableHttpEntityException) {
      return;
    }
    $list = $exception->getViolations();
    $ordered = iterator_to_array($list->getEntityViolations(), FALSE);
    foreach ($list->getFieldNames() as $field_name) {
      array_push($ordered, ...iterator_to_array($list->getByField($field_name), FALSE));
    }
    $this->violations = $ordered;
  }

  /**
   * Adds the codes and limits to the errors.
   */
  public function onResponse(ResponseEvent $event): void {
    $response = $event->getResponse();
    if ($this->violations === NULL || $response->getStatusCode() !== 422) {
      return;
    }
    $violations = $this->violations;
    $this->violations = NULL;
    $doc = json_decode((string) $response->getContent(), TRUE);
    if (!is_array($doc['errors'] ?? NULL)) {
      return;
    }
    foreach ($violations as $i => $violation) {
      if (!isset($doc['errors'][$i]) || $violation->getCode() === NULL) {
        continue;
      }
      $doc['errors'][$i]['code'] = $violation->getCode();
      $meta = [];
      foreach ($violation->getParameters() as $key => $value) {
        if (is_scalar($value)) {
          $meta[ltrim((string) $key, '@%:')] = $value;
        }
      }
      if ($meta !== []) {
        $doc['errors'][$i]['meta'] = $meta;
      }
    }
    $response->setContent(json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
  }

}
