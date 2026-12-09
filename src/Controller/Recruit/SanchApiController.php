<?php
declare(strict_types=1);

namespace App\Controller\Recruit;

use App\Controller\AppController;
use Cake\Core\Configure;
use Cake\Datasource\ConnectionManager;
use Cake\Event\EventInterface;
use Cake\Http\Client;
use Cake\Http\Response;
use cake\Log\Log;

class SanchApiController extends AppController
{
    public function beforeFilter(EventInterface $event): void
    {
        parent::beforeFilter($event);
        $this->FormProtection->setConfig('unlockedActions', [
            'syncNonteachingSanctionedPosts',
            'fetchNonteachingSanctionedPosts'
        ]);
    }

    public function fetchNonteachingSanctionedPosts(): Response
    {
        $this->Authorization->skipAuthorization();
        $this->request->allowMethod(['post']);

        $identity = $this->request->getAttribute('identity');
        if (!$identity) {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Authentication is required.'
            ], 401);
        }

        $userData = $identity->getOriginalData();
        if (($userData->role ?? null) !== 'sanstha') {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Access denied. Sanstha user required.'
            ], 403);
        }

        $sansthaCode = trim((string)($identity->Sanstha->code ?? ''));
        if ($sansthaCode === '') {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Sanstha code is not available for this user.'
            ], 400);
        }

        $schoolCode = trim((string)$this->request->getData('school_code'));
        if ($schoolCode === '' || !ctype_digit($schoolCode)) {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'A valid school code is required.'
            ], 400);
        }

        $academicYear = trim((string)$this->request->getData('ac_year'));
        if ($academicYear !== '2024-25' && $academicYear !== '2025-26') {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Only academic years 2024-25 and 2025-26 are supported.'
            ], 400);
        }

        $school = $this->fetchTable('Schools')->find()
            ->select(['udise_code', 'school_name'])
            ->where([
                'udise_code' => $schoolCode,
                'sanstha_code' => $sansthaCode
            ])
            ->first();

        if (!$school) {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'The selected school does not belong to this Sanstha.'
            ], 404);
        }

        $password = Configure::read('SANCH_NONTEACHING_API_PASSWORD');
        if (!is_string($password) || $password === '') {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'The Sanch API password is not configured on the server.'
            ], 500);
        }

        $http = new Client([
            'timeout' => 60,
            'connect_timeout' => 10
        ]);

        try {
            $apiResponse = $http->post(
                'https://education.maharashtra.gov.in/sanch/reports/sanchSanctionNonteachingPostsToStaffPortalAPI',
                json_encode([
                    'school_code' => (string)$school->udise_code,
                    'ac_year' => $academicYear,
                    'password' => $password
                ], JSON_THROW_ON_ERROR),
                [
                    'headers' => [
                        'Content-Type' => 'application/json',
                        'Accept' => 'application/json'
                    ]
                ]
            );
        } catch (\Cake\Http\Client\Exception\NetworkException $exception) {
            $this->log('Unable to connect to the Sanch non-teaching sanctioned-post API.', 'error');

            return $this->jsonResponse([
                'success' => false,
                'message' => 'Unable to connect to the Sanch API. Please try again later.'
            ], 502);
        }

        if (!$apiResponse->isOk()) {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'The Sanch API returned HTTP ' . $apiResponse->getStatusCode() . '.'
            ], 502);
        }

        $apiData = $apiResponse->getJson();
        if (!is_array($apiData)) {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'The Sanch API returned an invalid JSON response.'
            ], 502);
        }

        return $this->jsonResponse([
            'success' => true,
            'message' => 'Sanch API response received.',
            'school' => [
                'code' => (string)$school->udise_code,
                'name' => (string)$school->school_name
            ],
            'ac_year' => $academicYear,
            'api_response' => $apiData
        ]);
    }

    public function syncNonteachingSanctionedPosts(): Response
    {
        $this->Authorization->skipAuthorization();
        $this->request->allowMethod(['post']);

        $identity = $this->request->getAttribute('identity');
        if (!$identity) {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Authentication is required.'
            ], 401);
        }

        $userData = $identity->getOriginalData();
        if (($userData->role ?? null) !== 'sanstha') {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Access denied. Sanstha user required.'
            ], 403);
        }

        $sansthaCode = trim((string)($identity->Sanstha->code ?? ''));
        if ($sansthaCode === '') {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Sanstha code is not available for this user.'
            ], 400);
        }

        $schoolCode = trim((string)$this->request->getData('school_code'));
        if ($schoolCode === '' || !ctype_digit($schoolCode)) {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'A valid school code is required.'
            ], 400);
        }

        $academicYear = trim((string)$this->request->getData('ac_year'));
        if ($academicYear !== '2024-25') {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'Only academic year 2024-25 is supported for this sync.'
            ], 400);
        }

        $school = $this->fetchTable('Schools')->find()
            ->select(['udise_code', 'school_name'])
            ->where([
                'udise_code' => $schoolCode,
                'sanstha_code' => $sansthaCode
            ])
            ->first();

        if (!$school) {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'The selected school does not belong to this Sanstha.'
            ], 404);
        }

        $password = Configure::read('SANCH_NONTEACHING_API_PASSWORD');
        if (!is_string($password) || $password === '') {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'The Sanch API password is not configured on the server.'
            ], 500);
        }

        $http = new Client([
            'timeout' => 60,
            'connect_timeout' => 10
        ]);

        try {
            $apiResponse = $http->post(
                'https://education.maharashtra.gov.in/sanch/reports/sanchSanctionNonteachingPostsToStaffPortalAPI',
                json_encode([
                    'school_code' => (string)$school->udise_code,
                    'ac_year' => $academicYear,
                    'password' => $password
                ], JSON_THROW_ON_ERROR),
                [
                    'headers' => [
                        'Content-Type' => 'application/json',
                        'Accept' => 'application/json'
                    ]
                ]
            );
        } catch (\Cake\Http\Client\Exception\NetworkException $exception) {
            $this->log('Unable to connect to the Sanch non-teaching sanctioned-post API.', 'error');

            return $this->jsonResponse([
                'success' => false,
                'message' => 'Unable to connect to the Sanch API. Please try again later.'
            ], 502);
        }

        if (!$apiResponse->isOk()) {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'The Sanch API returned HTTP ' . $apiResponse->getStatusCode() . '.'
            ], 502);
        }

        $apiData = $apiResponse->getJson();

        Log::info('Sanch API response for school ' . $schoolCode . ' (ac_year: ' . $academicYear . '): ' . json_encode($apiData, JSON_THROW_ON_ERROR));

        if (!is_array($apiData)) {
            return $this->jsonResponse([
                'success' => false,
                'message' => 'The Sanch API returned an invalid JSON response.'
            ], 502);
        }

        try {
            $sanctionedPosts = $this->normalizeSanctionedPostResponse($apiData);
        } catch (\UnexpectedValueException $exception) {
            return $this->jsonResponse([
                'success' => false,
                'message' => $exception->getMessage()
            ], 502);
        }

        $connection = ConnectionManager::get('default');
        $connection->transactional(function () use (
            $connection,
            $school,
            $schoolCode,
            $academicYear,
            $sanctionedPosts
        ): void {
            $connection->execute(
                'DELETE FROM nonteaching_sanch_post_master WHERE schcd = :schcd AND ac_year = :ac_year',
                ['schcd' => $schoolCode, 'ac_year' => $academicYear]
            );

            foreach ($sanctionedPosts as $post) {
                $connection->execute(
                    '
                        INSERT INTO nonteaching_sanch_post_master (
                            schcd,
                            school_name,
                            ac_year,
                            posttype,
                            postid,
                            sanctioned_aided,
                            sanch_manyata_date_sec,
                            non_teaching_sm_date
                        ) VALUES (
                            :schcd,
                            :school_name,
                            :ac_year,
                            :posttype,
                            :postid,
                            :sanctioned_aided,
                            :sanch_manyata_date_sec,
                            :non_teaching_sm_date
                        )
                    ',
                    [
                        'schcd' => $schoolCode,
                        'school_name' => $school->school_name,
                        'ac_year' => $academicYear,
                        'posttype' => $post['posttype'],
                        'postid' => $post['postid'],
                        'sanctioned_aided' => $post['sanctioned_aided'],
                        'sanch_manyata_date_sec' => $post['sanch_manyata_date_sec'],
                        'non_teaching_sm_date' => $post['non_teaching_sm_date']
                    ]
                );
            }
        });

        return $this->jsonResponse([
            'success' => true,
            'message' => 'Sanctioned posts synchronized successfully.',
            'data' => [
                'school_code' => $schoolCode,
                'ac_year' => $academicYear,
                'post_count' => count($sanctionedPosts)
            ]
        ]);
    }

    /**
     * @param array<string|int, mixed> $apiData
     * @return list<array{
     *     posttype: int,
     *     postid: int,
     *     sanctioned_aided: int,
     *     sanch_manyata_date_sec: ?string,
     *     non_teaching_sm_date: ?string
     * }>
     */
    private function normalizeSanctionedPostResponse(array $apiData): array
    {
        $status = strtolower((string)($apiData['status'] ?? ''));
        $success = array_key_exists('success', $apiData)
            ? filter_var(
                $apiData['success'],
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE
            )
            : null;
        if (
            $success === false ||
            in_array($status, ['error', 'failed', 'failure'], true)
        ) {
            $message = $apiData['message'] ?? null;
            throw new \UnexpectedValueException(
                is_string($message) && trim($message) !== ''
                    ? $message
                    : 'The Sanch API reported that synchronization failed.'
            );
        }

        Log::info('Sanch API response for  ' . json_encode($apiData, JSON_THROW_ON_ERROR));
        $rows = $apiData['data']
            ?? $apiData['posts']
            ?? $apiData['result']
            ?? $apiData['records']
            ?? $apiData;

            Log::info('Sanch API data rows for  ' . json_encode($rows, JSON_THROW_ON_ERROR));

        if (is_array($rows) && !array_is_list($rows)) {
            foreach (['rows', 'posts', 'records', 'items', 'details', 'data'] as $listKey) {
                if (isset($rows[$listKey]) && is_array($rows[$listKey])) {
                    $rows = $rows[$listKey];
                    break;
                }
            }
        }

        if (!is_array($rows)) {
            throw new \UnexpectedValueException('The Sanch API response did not contain a post list.');
        }

        if (!array_is_list($rows)) {
            $rows = [$rows];
        }

        $rows = $this->flattenPostRows($rows);

        $hasSuccessSignal = $success === true ||
            in_array($status, ['success', 'ok'], true);
        if ($rows === [] && !$hasSuccessSignal) {
            throw new \UnexpectedValueException(
                'The Sanch API returned no posts without a successful response status.'
            );
        }

        $posts = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new \UnexpectedValueException('The Sanch API returned an invalid post record.');
            }

            $normalized = [];
            foreach ($row as $key => $value) {
                $normalized[strtolower(preg_replace('/[^a-z0-9]/i', '', (string)$key) ?? '')] = $value;
            }

            $postType = filter_var(
                $normalized['posttype'] ?? $normalized['posttypeid'] ?? null,
                FILTER_VALIDATE_INT
            );
            $postId = filter_var(
                $normalized['postid'] ?? $normalized['postcode'] ?? null,
                FILTER_VALIDATE_INT
            );
            $sanctionedPosts = filter_var(
                $normalized['sanctionedaided']
                    ?? $normalized['sanctionedposts']
                    ?? $normalized['sanctionedcount']
                    ?? $normalized['sanctionedpostcount']
                    ?? $normalized['numposts']
                    ?? null,
                FILTER_VALIDATE_INT
            );

            if ($postType === false || $postId === false || $sanctionedPosts === false) {
                $receivedKeys = implode(', ', array_map('strval', array_keys($row)));
                throw new \UnexpectedValueException(
                    'The Sanch API response is missing post type, post ID, or sanctioned count.' .
                    ($receivedKeys === '' ? '' : ' Received fields: ' . $receivedKeys . '.')
                );
            }

            $sanctionDate = $normalized['sanchmanyatadatesec'] ?? null;
            $smDate = $normalized['nonteachingsmdate'] ?? null;
            if (
                ($sanctionDate !== null && !is_string($sanctionDate)) ||
                ($smDate !== null && !is_string($smDate))
            ) {
                throw new \UnexpectedValueException('The Sanch API returned an invalid post date.');
            }
            $sanctionDate = $sanctionDate === '' ? null : $sanctionDate;
            $smDate = $smDate === '' ? null : $smDate;

            $posts[] = [
                'posttype' => $postType,
                'postid' => $postId,
                'sanctioned_aided' => $sanctionedPosts,
                'sanch_manyata_date_sec' => $sanctionDate,
                'non_teaching_sm_date' => $smDate
            ];
        }

        return $posts;
    }

    /**
     * @param array<array-key, mixed> $rows
     * @return list<array<string|int, mixed>>
     */
    private function flattenPostRows(array $rows): array
    {
        $flattened = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new \UnexpectedValueException('The Sanch API returned an invalid post record.');
            }

            if (array_is_list($row)) {
                array_push($flattened, ...$this->flattenPostRows($row));
                continue;
            }

            $flattened[] = $row;
        }

        return $flattened;
    }

    private function jsonResponse(array $body, int $status = 200): Response
    {
        return $this->response
            ->withStatus($status)
            ->withType('application/json')
            ->withStringBody(json_encode($body, JSON_THROW_ON_ERROR));
    }
}
