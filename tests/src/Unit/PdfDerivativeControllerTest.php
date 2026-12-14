<?php

namespace Drupal\Tests\islandora_scribe\Unit;

use Drupal\Core\Database\Connection;
use Drupal\Core\Field\FieldItemList;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\State\StateInterface;
use Drupal\file\FileInterface;
use Drupal\islandora\IslandoraUtils;
use Drupal\islandora\MediaSource\MediaSourceService;
use Drupal\islandora_scribe\Controller\DerivativeController;
use Drupal\media\MediaInterface;
use Drupal\media\MediaTypeInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;

/**
 * Checks PDF delivery is tied to the still-current preservation file.
 */
final class PdfDerivativeControllerTest extends TestCase {

  /**
   * Checks delivery and rejects stale sources.
   */
  public function testPdfDeliveryAndStaleSource(): void {
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(TRUE);
    $container = new ContainerBuilder();
    $container->set('lock', $lock);
    $state = $this->createMock(StateInterface::class);
    $state->method('get')->willReturn([
      'operation' => str_repeat('a', 32),
      'source_changed' => 0,
      'source_size' => 0,
      'original_media' => '',
      'original_file' => '',
    ]);
    $container->set('state', $state);
    \Drupal::setContainer($container);
    $field = $this->getMockBuilder(FieldItemList::class)->disableOriginalConstructor()->onlyMethods(['__get'])->getMock();
    $field->method('__get')->with('uri')->willReturn('http://pcdm.org/use#OriginalFile');
    $originalTerm = $this->createMock(TermInterface::class);
    $originalTerm->method('get')->with('field_external_uri')->willReturn($field);
    $masterTerm = $this->createMock(TermInterface::class);
    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn('100');
    $type = $this->createMock(MediaTypeInterface::class);
    $type->method('id')->willReturn('document');
    $master = $this->createMock(MediaInterface::class);
    $master->method('id')->willReturn('11');
    $file = $this->createMock(FileInterface::class);
    $file->method('id')->willReturn('22');
    $file->method('getMimeType')->willReturn('application/pdf');
    $file->method('getChangedTime')->willReturnOnConsecutiveCalls(1, 0);
    $file->method('getSize')->willReturn(0);
    $utils = $this->createMock(IslandoraUtils::class);
    $utils->method('getTermForUri')->willReturnMap([
      ['http://pcdm.org/use#PreservationMasterFile', $masterTerm],
      ['http://pcdm.org/use#OriginalFile', $originalTerm],
    ]);
    $utils->method('getMediaWithTerm')->willReturnMap([
      [$node, $masterTerm, $master],
      [$node, $originalTerm, NULL],
    ]);
    $service = $this->createMock(MediaSourceService::class);
    $service->method('getSourceFile')->with($master)->willReturn($file);
    $service->expects(self::once())->method('putToNode')->with($node, $type, $originalTerm, self::anything(), 'application/pdf', self::anything());
    $controller = new DerivativeController($service, $this->createMock(Connection::class), $utils);
    $operation = str_repeat('a', 32);
    $request = Request::create('/', 'PUT', [], [], [], [
      'CONTENT_TYPE' => 'application/pdf',
      'HTTP_CONTENT_LOCATION' => 'private://derivatives/scribe-pdf/100/' . $operation . '.pdf',
    ], '%PDF-test');
    self::assertSame(409, $controller->receivePdf($operation, $node, $type, $originalTerm, '11', '23', $request)->getStatusCode());
    self::assertSame(409, $controller->receivePdf(str_repeat('b', 32), $node, $type, $originalTerm, '11', '22', Request::create('/', 'PUT', [], [], [], [
      'CONTENT_TYPE' => 'application/pdf',
      'HTTP_CONTENT_LOCATION' => 'private://derivatives/scribe-pdf/100/' . str_repeat('b', 32) . '.pdf',
    ], '%PDF-test'))->getStatusCode());
    self::assertSame(409, $controller->receivePdf($operation, $node, $type, $originalTerm, '11', '22', $request)->getStatusCode());
    self::assertSame(204, $controller->receivePdf($operation, $node, $type, $originalTerm, '11', '22', $request)->getStatusCode());
  }

}
