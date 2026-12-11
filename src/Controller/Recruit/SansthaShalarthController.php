<?php

namespace App\Controller\Recruit;

use App\Controller\AppController;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\TableRegistry;
use Cake\Http\Client;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Response;
use Cake\I18n\FrozenTime;
use DateTime;
use stdClass;
use Cake\Routing\Router;
use Cake\Core\Configure;
use Laminas\Diactoros\UploadedFile;
use App\Service\EsdlStorageService;
use App\Service\SmsNotificationService;
use App\Service\SmsService;
use Cake\Log\Log;
use App\Service\WorkingShalarthEmployeeApiService;



class SansthaShalarthController extends AppController
{
    private $user_id;
    private $username;
    private $UD;
    
    public function initialize(): void
    {
        parent::initialize();
    }

    public function beforeFilter(\Cake\Event\EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->FormProtection->setConfig('unlockedActions', [
            'syncWorkingEmployeePostSummary',
            'syncNonteachingWorkingPost'
        ]);
    }

public function syncNonteachingWorkingPost(): Response
{
    // Reuse your existing synchronization method
    return $this->syncWorkingEmployeePostSummary();
}

  
public function syncWorkingEmployeePostSummary(): Response
{
    $this->request->allowMethod(['post']);

    $identity = $this->request->getAttribute('identity');
    if (!$identity) {
        return $this->jsonError('Authentication is required.', 401);
    }

    $userData = $identity->getOriginalData();
    if (($userData->role ?? null) !== 'sanstha') {
        return $this->jsonError('Access denied. Sanstha user required.', 403);
    }

    $prefix = trim((string)$this->request->getData('prefix'));
    if (!in_array($prefix, ['P', 'S', 'HS'], true)) {
        return $this->jsonError('PREFIX must be P, S or HS.', 400);
    }

    $sansthaCode = trim((string)($identity->Sanstha->code ?? ''));
    if ($sansthaCode === '') {
        return $this->jsonError('Sanstha code is not available for this user.', 400);
    }

    try {
        $apiService = new WorkingShalarthEmployeeApiService();

        Log::info('Syncing working employee post summary for Sanstha: ' . $sansthaCode . ', Prefix: ' . $prefix);

        $apiData = $apiService->fetchSummary($sansthaCode, $prefix);

        Log::info('Working Employee API response: ' . json_encode($apiData, JSON_THROW_ON_ERROR));

        if (!empty($apiData['not_found'])) {
            $message = $apiData['message'] ?? null;
            if (!is_string($message)) {
                throw new \UnexpectedValueException(
                    'The external API returned an invalid no-data response.'
                );
            }

            return $this->jsonError($message, 404);
        }

        $saveResult = $this->saveWorkingEmployeePostSummaryData(
            $apiData
        );

        Log::info('Working employee post summary synchronized successfully: ' . json_encode($saveResult, JSON_THROW_ON_ERROR));
        return $this->response
            ->withType('application/json')
            ->withStringBody(json_encode([
                'success' => true,
                'message' => 'Working employee data synchronized successfully.',
                'data' => $saveResult
            ], JSON_THROW_ON_ERROR));

    } catch (\Throwable $e) {

        $this->log(
            'Working Employee API Sync Error: ' . $e->getMessage(),
            'error'
        );

        return $this->response
            ->withStatus(500)
            ->withType('application/json')
            ->withStringBody(json_encode([
                'success' => false,
                'message' => 'Unable to synchronize working employee data.',
                'error' => $e->getMessage()
            ], JSON_THROW_ON_ERROR));
    }
}

private function jsonError(string $message, int $status): Response
{
    return $this->response
        ->withStatus($status)
        ->withType('application/json')
        ->withStringBody(json_encode([
                'success' => false,
                'message' => $message
        ], JSON_THROW_ON_ERROR));
}




/**
 * Save working employee post summary.
 *
 * Saves:
 * 1. Sanstha summary
 * 2. UDISE details
 * 3. School details
 * 4. Post details
 *
 * All records are saved in one transaction.
 */



/**
 * Insert or update working employee summary.
 */
private function saveWorkingEmployeePostSummaryData(array $response): array
{
    if (
        empty($response['success']) ||
        empty($response['sanstha']['sanstha_code'])
    ) {
        throw new \InvalidArgumentException(
            'Invalid working employee API response.'
        );
    }

    $sanstha = $response['sanstha'];
    $sansthaCode = trim($sanstha['sanstha_code']);

    $summaryTable = TableRegistry::getTableLocator()
        ->get('NonteachingWorkingPostSummaries');

    $udiseTable = TableRegistry::getTableLocator()
        ->get('NonteachingWorkingPostUdises');

    $schoolTable = TableRegistry::getTableLocator()
        ->get('NonteachingWorkingPostSchools');

    $postTable = TableRegistry::getTableLocator()
        ->get('NonteachingWorkingPostDetails');

    $connection = $summaryTable->getConnection();

    return $connection->transactional(
        function () use (
            $response,
            $sanstha,
            $sansthaCode,
            $summaryTable,
            $udiseTable,
            $schoolTable,
            $postTable
        ) {
            // ---------------------------------
            // STEP 1: CHECK EXISTING SUMMARY
            // ---------------------------------

            $summaryEntity = $summaryTable->find()
                ->where(['sanstha_code' => $sansthaCode])
                ->first();

            $isNewSummary = !$summaryEntity;

            $summaryData = [
                'sanstha_code' => $sansthaCode,
                'total_udises' => $sanstha['sanstha_summary']['udises'] ?? 0,
                'total_schools' => $sanstha['sanstha_summary']['schools'] ?? 0,
                'total_staff' => $sanstha['sanstha_summary']['staff'] ?? 0,
                'generated_at' => !empty($response['generatedAt'])
                    ? new \DateTimeImmutable($response['generatedAt'])
                    : null
            ];

            if ($isNewSummary) {
                $summaryEntity = $summaryTable->newEntity($summaryData);
            } else {
                $summaryEntity = $summaryTable->patchEntity(
                    $summaryEntity,
                    $summaryData
                );
            }

            $summaryEntity = $summaryTable->saveOrFail($summaryEntity);

            $summaryId = $summaryEntity->id;

            // ---------------------------------
            // STEP 2: DELETE OLD CHILD RECORDS
            // ---------------------------------
            // deleteOrFail triggers the configured dependent
            // association callbacks for schools and posts.

            $oldUdises = $udiseTable->find()
                ->where(['summary_id' => $summaryId])
                ->all();

            foreach ($oldUdises as $oldUdise) {
                $udiseTable->deleteOrFail($oldUdise);
            }

            // ---------------------------------
            // STEP 3: INSERT LATEST UDISE DATA
            // ---------------------------------

            $udiseCount = 0;
            $schoolCount = 0;
            $postCount = 0;

            foreach ($sanstha['udises'] ?? [] as $udiseData) {

                $udiseEntity = $udiseTable->newEntity([
                    'summary_id' => $summaryId,
                    'udise' => $udiseData['udise'] ?? null,
                    'total_schools' => $udiseData['summary']['schools'] ?? 0,
                    'total_staff' => $udiseData['summary']['staff'] ?? 0
                ]);

                $udiseEntity = $udiseTable->saveOrFail($udiseEntity);

                $udiseId = $udiseEntity->id;
                $udiseCount++;

                // ---------------------------------
                // STEP 4: INSERT SCHOOL DATA
                // ---------------------------------

                foreach ($udiseData['schools'] ?? [] as $schoolData) {

                    $schoolEntity = $schoolTable->newEntity([
                        'udise_id' => $udiseId,
                        'school_udise_id' => $udiseData['udise'] ?? null,
                        'ddo_code' => $schoolData['ddoCode'] ?? null,
                        'school_name' => $schoolData['schoolName'] ?? null,
                        'total_staff' => $schoolData['staff'] ?? 0
                    ]);

                    $schoolEntity = $schoolTable->saveOrFail($schoolEntity);

                    $schoolId = $schoolEntity->id;
                    $schoolCount++;

                    // ---------------------------------
                    // STEP 5: INSERT POST DATA
                    // ---------------------------------

                    foreach ($schoolData['posts'] ?? [] as $postData) {

                        $postEntity = $postTable->newEntity([
                            'school_id' => $schoolId,
                            'school_udise_id' => $udiseData['udise'] ?? null,
                            'ddo_code' => $schoolData['ddoCode'] ?? null,
                            'post_id' => $postData['postId'] ?? null,
                            'post_name' => $postData['postName'] ?? 'Unknown',
                            'total_staff' => $postData['staff'] ?? 0,
                            'prefix' => $schoolData['prefix'] ?? null
                        ]);

                        $postTable->saveOrFail($postEntity);
                        $postCount++;
                    }
                }
            }

            return [
                'operation' => $isNewSummary ? 'inserted' : 'updated',
                'summary_id' => $summaryId,
                'sanstha_code' => $sansthaCode,
                'udise_count' => $udiseCount,
                'school_count' => $schoolCount,
                'post_count' => $postCount
            ];
        }
    );
}

private function saveWorkingEmployeePostSummaryData_old(array $response): array
{
    if (
        empty($response['success']) ||
        empty($response['sanstha']['sanstha_code'])
    ) {
        throw new \InvalidArgumentException(
            'Invalid working employee API response.'
        );
    }

    $sanstha = $response['sanstha'];

    $summaryTable = TableRegistry::getTableLocator()
        ->get('NonteachingWorkingPostSummaries');

    $udiseTable = TableRegistry::getTableLocator()
        ->get('NonteachingWorkingPostUdises');

    $schoolTable = TableRegistry::getTableLocator()
        ->get('NonteachingWorkingPostSchools');

    $postTable = TableRegistry::getTableLocator()
        ->get('NonteachingWorkingPostDetails');

    $connection = $summaryTable->getConnection();

    return $connection->transactional(
        function () use (
            $response,
            $sanstha,
            $summaryTable,
            $udiseTable,
            $schoolTable,
            $postTable
        ) {

            // 1. Save Sanstha summary
            $summaryEntity = $summaryTable->newEntity([

                'sanstha_code' => $sanstha['sanstha_code'],

                'total_udises' =>
                    $sanstha['sanstha_summary']['udises'] ?? 0,

                'total_schools' =>
                    $sanstha['sanstha_summary']['schools'] ?? 0,

                'total_staff' =>
                    $sanstha['sanstha_summary']['staff'] ?? 0,

                'generated_at' => !empty($response['generatedAt'])
                    ? new \DateTimeImmutable($response['generatedAt'])
                    : null

            ]);

            $summaryEntity = $summaryTable->saveOrFail($summaryEntity);

            $summaryId = $summaryEntity->id;

            $udiseCount = 0;
            $schoolCount = 0;
            $postCount = 0;

            // 2. Save UDISE details
            foreach ($sanstha['udises'] ?? [] as $udiseData) {

                $udiseEntity = $udiseTable->newEntity([

                    'summary_id' => $summaryId,

                    'udise' => $udiseData['udise'] ?? null,

                    'total_schools' =>
                        $udiseData['summary']['schools'] ?? 0,

                    'total_staff' =>
                        $udiseData['summary']['staff'] ?? 0

                ]);

                $udiseEntity = $udiseTable->saveOrFail($udiseEntity);

                $udiseId = $udiseEntity->id;

                $udiseCount++;

                // 3. Save school details
                foreach ($udiseData['schools'] ?? [] as $schoolData) {

                    $schoolEntity = $schoolTable->newEntity([

                        'udise_id' => $udiseId,

                        'ddo_code' =>
                            $schoolData['ddoCode'] ?? null,

                        'school_name' =>
                            $schoolData['schoolName'] ?? null,

                        'total_staff' =>
                            $schoolData['staff'] ?? 0

                    ]);

                    $schoolEntity = $schoolTable->saveOrFail($schoolEntity);

                    $schoolId = $schoolEntity->id;

                    $schoolCount++;

                    // 4. Save post details
                    foreach ($schoolData['posts'] ?? [] as $postData) {

                        $postEntity = $postTable->newEntity([

                            'school_id' => $schoolId,

                            'post_id' =>
                                $postData['postId'] ?? null,

                            'post_name' =>
                                $postData['postName'] ?? 'Unknown',

                            'total_staff' =>
                                $postData['staff'] ?? 0

                        ]);

                        $postTable->saveOrFail($postEntity);

                        $postCount++;
                    }
                }
            }

            return [
                'summary_id' => $summaryId,
                'udise_count' => $udiseCount,
                'school_count' => $schoolCount,
                'post_count' => $postCount
            ];
        }
    );
}



  }
