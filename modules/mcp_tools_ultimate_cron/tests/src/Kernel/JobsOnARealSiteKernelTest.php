<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_ultimate_cron\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\ultimate_cron\Entity\CronJob;

/**
 * Ultimate Cron's jobs on a real site: listed, run, logged, switched off.
 *
 * The module's other tests run the service against mocks. The job log was
 * read from the database logger's table, so a job set to Ultimate Cron's
 * cache logger had run and the tool said it had no runs.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_ultimate_cron')]
final class JobsOnARealSiteKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // CI builds a site without Ultimate Cron; the contrib check of the
    // harness runs this on a site that has it.
    if (!$this->container->get('extension.list.module')->exists('ultimate_cron')) {
      $this->markTestSkipped('Needs ultimate_cron in the codebase (the full test site has it).');
    }
    $this->enableModules(['ultimate_cron', 'mcp_tools_ultimate_cron']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installSchema('ultimate_cron', ['ultimate_cron_log', 'ultimate_cron_lock']);
    $this->installConfig(['system', 'ultimate_cron', 'mcp_tools']);
    $this->container->get('ultimate_cron.discovery')->discoverCronJobs();
    $this->installEntitySchema('user');
    // User 1 is not the user of the tests: they run as one who may.
    $this->createUser();
    $this->setUpCurrentUser([], ['run cron jobs', 'administer ultimate cron']);
  }

  /**
   * A job is listed, runs, is in its log, and is refused when switched off.
   */
  public function testAJobRunsAndIsLogged(): void {
    $service = $this->container->get('mcp_tools_ultimate_cron.ultimate_cron_service');
    $this->assertNotNull(CronJob::load('dblog_cron'), 'Ultimate Cron no longer makes a job of dblog_cron: this test no longer shows what it is for.');
    $listed = $service->listJobs();
    $this->assertTrue($listed['success'], json_encode($listed));
    $this->assertContains('dblog_cron', array_column($listed['data']['jobs'] ?? [], 'id'), json_encode($listed));

    $ran = $service->runJob('dblog_cron');
    $this->assertTrue($ran['success'], json_encode($ran));
    $logs = $service->getJobLogs('dblog_cron');
    $this->assertTrue($logs['success'], json_encode($logs));
    $this->assertSame(1, $logs['data']['count'], json_encode($logs));
    $this->assertNotNull($logs['data']['logs'][0]['end_time']);

    $this->assertTrue($service->disableJob('dblog_cron')['success']);
    $refused = $service->runJob('dblog_cron');
    $this->assertFalse($refused['success']);
    $this->assertSame('JOB_DISABLED', $refused['code']);
    $this->assertTrue($service->enableJob('dblog_cron')['success']);
  }

  /**
   * A job that logs to the cache: its run is in the answer.
   */
  public function testAJobOnTheCacheLoggerIsLogged(): void {
    $job = CronJob::load('dblog_cron');
    $job->set('logger', ['id' => 'cache', 'configuration' => []]);
    $job->save();
    $service = $this->container->get('mcp_tools_ultimate_cron.ultimate_cron_service');

    $ran = $service->runJob('dblog_cron');
    $this->assertTrue($ran['success'], json_encode($ran));
    $logs = $service->getJobLogs('dblog_cron');
    $this->assertTrue($logs['success'], json_encode($logs));
    $this->assertSame(1, $logs['data']['count'], 'The job ran and logged to the cache, and the answer has no run: ' . json_encode($logs));
  }

  /**
   * Without Ultimate Cron's permissions a job is neither run nor switched.
   */
  public function testWithoutThePermissionsNothingIsDone(): void {
    $service = $this->container->get('mcp_tools_ultimate_cron.ultimate_cron_service');
    // A run by who may, so that there is a log to keep from the reader.
    $this->assertTrue($service->runJob('dblog_cron')['success']);
    $lid = CronJob::load('dblog_cron')->loadLatestLogEntry()->lid;
    $this->setUpCurrentUser([], ['access content']);
    // The list and a job's details give no last run: it is the log.
    $listed = array_column($service->listJobs()['data']['jobs'] ?? [], NULL, 'id');
    $this->assertNull($listed['dblog_cron']['last_status'] ?? NULL, 'The job list gave the last run to a user who may not read the logs: ' . json_encode($listed['dblog_cron'] ?? NULL));
    foreach (['run' => fn() => $service->runJob('dblog_cron'), 'disable' => fn() => $service->disableJob('dblog_cron'), 'read the logs of' => fn() => $service->getJobLogs('dblog_cron')] as $what => $call) {
      $result = $call();
      $this->assertSame('ACCESS_DENIED', $result['code'] ?? NULL, "A user without Ultimate Cron's permissions could $what a job: " . json_encode($result));
    }
    $this->assertTrue(CronJob::load('dblog_cron')->status());
    // No run was logged since: asked of Ultimate Cron itself.
    $this->assertSame($lid, CronJob::load('dblog_cron')->loadLatestLogEntry()->lid);
  }

}
