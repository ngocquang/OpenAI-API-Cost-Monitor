<?php

declare(strict_types=1);

/**
 * OpenAI API Usage Monitor
 *
 * Monitors OpenAI API usage and sends alerts when budget thresholds are exceeded.
 * - 80%: Warning alert
 * - 100%: Critical alert
 * - 120%: Emergency alert with "Confirm Remove All API Keys" button
 * - 150%: Emergency alert + automatic API key removal
 */

// Load environment variables
$envFile = __DIR__ . '/.env';
if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos($line, '=') !== false && strpos($line, '#') !== 0) {
            putenv(trim($line));
        }
    }
}

// Configuration
$apiKey = getenv('OPENAI_ADMIN_KEY') ?: '';
$telegramBotToken = getenv('TELEGRAM_KEY') ?: '';
$telegramChatId = getenv('TELEGRAM_GROUP_ID') ?: '';
$configFile = __DIR__ . '/configs.yml';

/**
 * Parse YAML configuration file
 */
function parseYamlConfig(string $filePath): array
{
    if (!file_exists($filePath)) {
        throw new RuntimeException("Config file not found: {$filePath}");
    }

    $content = file_get_contents($filePath);
    $lines = explode("\n", $content);
    $config = [];
    $currentProject = null;

    foreach ($lines as $line) {
        if (empty(trim($line))) {
            continue;
        }

        // Check if it's a project ID line (no leading spaces)
        if (preg_match('/^([a-zA-Z0-9_]+):$/', trim($line), $matches)) {
            $currentProject = $matches[1];
            $config[$currentProject] = [];
        } elseif ($currentProject !== null && preg_match('/^\s+(\w+):\s*(.+)$/', $line, $matches)) {
            $key = $matches[1];
            $value = trim($matches[2]);

            // Convert numeric values
            if (is_numeric($value)) {
                $value = (float) $value;
            }

            $config[$currentProject][$key] = $value;
        }
    }

    return $config;
}

/**
 * Make HTTP request to OpenAI API
 */
function makeApiRequest(string $url, string $apiKey, string $method = 'GET'): array
{
    $ch = curl_init();

    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json',
        ],
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_TIMEOUT => 30,
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($error) {
        throw new RuntimeException("cURL error: {$error}");
    }

    $data = json_decode($response, true);

    if ($httpCode >= 400) {
        $errorMsg = $data['error']['message'] ?? 'Unknown API error';
        throw new RuntimeException("API error ({$httpCode}): {$errorMsg}");
    }

    return $data ?? [];
}

/**
 * Get organization costs from OpenAI API (fetches all pages for all projects)
 * @see https://platform.openai.com/docs/api-reference/usage/costs
 */
function getOrganizationCosts(string $apiKey): array
{
    // First day of current month in UTC
    $startTime = strtotime(gmdate('Y-m-01 00:00:00'));

    $allData = [];
    $afterCursor = null;

    do {
        $queryParams = [
            'start_time' => $startTime,
            'bucket_width' => '1d',
            'group_by' => 'project_id',
            'limit' => 31,  // Max days in a month
        ];

        if ($afterCursor !== null) {
            $queryParams['after'] = $afterCursor;
        }

        $params = http_build_query($queryParams);
        $url = "https://api.openai.com/v1/organization/costs?{$params}";

        $response = makeApiRequest($url, $apiKey);

        // Collect data from this page
        $pageData = $response['data'] ?? [];
        $allData = array_merge($allData, $pageData);

        // Check if there are more pages
        $hasMore = $response['has_more'] ?? false;
        $afterCursor = $response['next_page'] ?? null;

    } while ($hasMore && $afterCursor !== null);

    return ['data' => $allData];
}

/**
 * Get all organization projects
 * @see https://platform.openai.com/docs/api-reference/projects/list
 */
function getOrganizationProjects(string $apiKey): array
{
    $allProjects = [];
    $afterCursor = null;

    do {
        $queryParams = ['limit' => 100];
        if ($afterCursor !== null) {
            $queryParams['after'] = $afterCursor;
        }

        $params = http_build_query($queryParams);
        $url = "https://api.openai.com/v1/organization/projects?{$params}";

        $response = makeApiRequest($url, $apiKey);

        $pageData = $response['data'] ?? [];
        $allProjects = array_merge($allProjects, $pageData);

        $hasMore = $response['has_more'] ?? false;
        $afterCursor = $response['last_id'] ?? null;

    } while ($hasMore && $afterCursor !== null);

    return $allProjects;
}

/**
 * Get project API keys
 * @see https://api.openai.com/v1/organization/projects/{project_id}/api_keys
 */
function getProjectApiKeys(string $apiKey, string $projectId): array
{
    $url = "https://api.openai.com/v1/organization/projects/{$projectId}/api_keys";

    return makeApiRequest($url, $apiKey);
}

/**
 * Delete an API key from a project
 * @see https://api.openai.com/v1/organization/projects/{project_id}/api_keys/{key_id}
 */
function deleteApiKey(string $apiKey, string $projectId, string $keyId): array
{
    $url = "https://api.openai.com/v1/organization/projects/{$projectId}/api_keys/{$keyId}";

    return makeApiRequest($url, $apiKey, 'DELETE');
}

/**
 * Send alert to Telegram
 * @see https://core.telegram.org/bots/api#sendmessage
 */
function sendTelegramAlert(string $botToken, string $chatId, string $message, string $level = 'warning', ?array $inlineKeyboard = null): bool
{
    if (empty($botToken) || empty($chatId)) {
        echo "[{$level}] {$message}\n";
        return true;
    }

    $emojis = [
        'warning' => '⚠️',
        'critical' => '🔴',
        'emergency' => '🚨',
        'info' => 'ℹ️',
    ];

    $emoji = $emojis[$level] ?? '📢';
    $formattedMessage = "{$emoji} *" . strtoupper($level) . ": OpenAI Budget Alert*\n\n{$message}";

    $url = "https://api.telegram.org/bot{$botToken}/sendMessage";

    $payload = [
        'chat_id' => $chatId,
        'text' => $formattedMessage,
        'parse_mode' => 'Markdown',
    ];

    // Add inline keyboard if provided (for confirmation buttons)
    if ($inlineKeyboard !== null) {
        $payload['reply_markup'] = json_encode([
            'inline_keyboard' => $inlineKeyboard
        ]);
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);

    $result = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200) {
        echo "Telegram API error: {$result}\n";
        return false;
    }

    return true;
}

/**
 * Remove all API keys from a project
 */
function removeAllProjectApiKeys(string $apiKey, string $projectId, string $projectName): array
{
    $removedKeys = [];

    try {
        $keysResponse = getProjectApiKeys($apiKey, $projectId);
        $keys = $keysResponse['data'] ?? [];

        // print_r($keys);

        foreach ($keys as $key) {
            $keyId = $key['id'];
            $keyName = $key['name'] ?? $keyId;
            try {
                  deleteApiKey($apiKey, $projectId, $keyId);
                  $removedKeys[] = $keyName;
                  echo "Removed API key '{$keyName}' from project {$projectName}\n";
            } catch (Exception $e) {
                echo "Failed to remove API key '{$keyName}': " . $e->getMessage() . "\n";
            }
        }
    } catch (Exception $e) {
        echo "Failed to get API keys for project {$projectName}: " . $e->getMessage() . "\n";
    }

    return $removedKeys;
}

/**
 * Main monitoring function
 */
function runMonitor(string $apiKey, string $configFile, string $telegramBotToken, string $telegramChatId): void
{
    echo "=== OpenAI API Usage Monitor ===\n";
    echo "Started at: " . gmdate('Y-m-d H:i:s') . " UTC\n\n";

    if (empty($apiKey)) {
        throw new RuntimeException('OPENAI_ADMIN_KEY environment variable is not set');
    }

    // Load project configurations
    $projects = parseYamlConfig($configFile);

    if (empty($projects)) {
        throw new RuntimeException('No projects found in configuration');
    }

    $projectIds = array_keys($projects);

    echo "Monitoring " . count($projectIds) . " projects...\n\n";

    // Get costs from API (fetch all projects)
    try {
        $costsResponse = getOrganizationCosts($apiKey);
    } catch (Exception $e) {
        $errorMsg = "Failed to fetch organization costs: " . $e->getMessage();
        sendTelegramAlert($telegramBotToken, $telegramChatId, $errorMsg, 'critical');
        throw $e;
    }

    // Process costs data - structure: data[].results[].{project_id, amount.value}
    $buckets = $costsResponse['data'] ?? [];

    // Aggregate costs by project
    $projectCosts = [];
    foreach ($buckets as $bucket) {
        $results = $bucket['results'] ?? [];
        foreach ($results as $result) {
            $projectId = $result['project_id'] ?? null;
            if ($projectId && isset($result['amount']['value'])) {
                if (!isset($projectCosts[$projectId])) {
                    $projectCosts[$projectId] = 0;
                }
                $projectCosts[$projectId] += (float) $result['amount']['value'];
            }
        }
    }

    // Check for unmonitored projects (projects with costs but not in configs.yml)
    $unmonitoredProjects = [];
    foreach ($projectCosts as $projectId => $cost) {
        if (!isset($projects[$projectId]) && $cost > 0) {
            $unmonitoredProjects[$projectId] = $cost;
        }
    }

    if (!empty($unmonitoredProjects)) {
        // Fetch all organization projects to get project names
        $orgProjects = [];
        try {
            $orgProjectsList = getOrganizationProjects($apiKey);
            foreach ($orgProjectsList as $proj) {
                $orgProjects[$proj['id']] = $proj['name'] ?? $proj['id'];
            }
        } catch (Exception $e) {
            echo "Warning: Could not fetch organization projects: " . $e->getMessage() . "\n";
        }

        $unmonitoredList = [];
        foreach ($unmonitoredProjects as $projectId => $cost) {
            $projectName = $orgProjects[$projectId] ?? 'Unknown';
            $unmonitoredList[] = "• {$projectName} ({$projectId}): \$" . number_format($cost, 2);
        }
        $message = "⚠️ UNMONITORED PROJECTS DETECTED\n\n" .
                   "The following projects have API usage but are NOT configured in configs.yml:\n\n" .
                   implode("\n", $unmonitoredList) . "\n\n" .
                   "Please add these projects to configs.yml to monitor their budget.";

        sendTelegramAlert($telegramBotToken, $telegramChatId, $message, 'warning');
        echo "⚠️ Found " . count($unmonitoredProjects) . " unmonitored project(s) - alert sent\n\n";
    }

    // Check each project against budget thresholds
    foreach ($projects as $projectId => $config) {
        $projectName = $config['name'] ?? $projectId;
        $budget = (float) ($config['budget'] ?? 0);
        $currentCost = $projectCosts[$projectId] ?? 0;

        if ($budget <= 0) {
            echo "[{$projectName}] No budget set, skipping...\n";
            continue;
        }

        $usagePercent = ($currentCost / $budget) * 100;

        echo "[{$projectName}]\n";
        echo "  Budget: \${$budget}\n";
        echo "  Current Cost: \$" . number_format($currentCost, 2) . "\n";
        echo "  Usage: " . number_format($usagePercent, 1) . "%\n";

        // Check thresholds
        if ($usagePercent >= 150) {
            // 150%: Emergency + automatic API key removal
            $message = "🛑 EMERGENCY: Project '{$projectName}' has exceeded 150% of budget!\n" .
                       "Budget: \${$budget} | Current: \$" . number_format($currentCost, 2) . " (" . number_format($usagePercent, 1) . "%)\n" .
                       "ACTION: Automatically removing all API keys for this project.";

            sendTelegramAlert($telegramBotToken, $telegramChatId, $message, 'emergency');

            $removedKeys = removeAllProjectApiKeys($apiKey, $projectId, $projectName);

            if (!empty($removedKeys)) {
                $keysList = implode(', ', $removedKeys);
                sendTelegramAlert(
                    $telegramBotToken,
                    $telegramChatId,
                    "Removed " . count($removedKeys) . " API keys from project '{$projectName}': {$keysList}",
                    'info'
                );
            }

            echo "  🛑 EMERGENCY: API keys automatically removed!\n";
        } elseif ($usagePercent >= 120) {
            // 120%: Emergency with confirmation button
            $message = "🚨 EMERGENCY: Project '{$projectName}' has exceeded 120% of budget!\n" .
                       "Budget: \${$budget} | Current: \$" . number_format($currentCost, 2) . " (" . number_format($usagePercent, 1) . "%)\n" .
                       "Click the button below to remove all API keys for this project.";

            // Create inline keyboard with confirm button
            $inlineKeyboard = [
                [
                    [
                        'text' => '⚠️ Remove API Keys (affect in 5 mins)',
                        'callback_data' => 'remove_keys:' . $projectId
                    ]
                ]
            ];

            sendTelegramAlert($telegramBotToken, $telegramChatId, $message, 'emergency', $inlineKeyboard);
            echo "  🚨 EMERGENCY ALERT SENT (with confirm button)\n";
        } elseif ($usagePercent >= 100) {
            // Critical alert
            $message = "🔴 CRITICAL: Project '{$projectName}' has exceeded 100% of budget!\n" .
                       "Budget: \${$budget} | Current: \$" . number_format($currentCost, 2) . " (" . number_format($usagePercent, 1) . "%)";

            sendTelegramAlert($telegramBotToken, $telegramChatId, $message, 'critical');
            echo "  🔴 CRITICAL ALERT SENT\n";
        } elseif ($usagePercent >= 80) {
            // Warning alert
            $message = "⚠️ WARNING: Project '{$projectName}' has reached 80% of budget.\n" .
                       "Budget: \${$budget} | Current: \$" . number_format($currentCost, 2) . " (" . number_format($usagePercent, 1) . "%)";

            sendTelegramAlert($telegramBotToken, $telegramChatId, $message, 'warning');
            echo "  ⚠️ WARNING ALERT SENT\n";
        } else {
            echo "  ✅ Within budget\n";
        }

        echo "\n";
    }

    echo "Monitor completed at: " . gmdate('Y-m-d H:i:s') . " UTC\n";
}

/**
 * Get Telegram updates using polling (no webhook required)
 * @see https://core.telegram.org/bots/api#getupdates
 */
function getTelegramUpdates(string $botToken, int $offset = 0): array
{
    $url = "https://api.telegram.org/bot{$botToken}/getUpdates";

    $params = [
        'offset' => $offset,
        'limit' => 100,
        'timeout' => 0,
        'allowed_updates' => ['callback_query'],
    ];

    $ch = curl_init($url . '?' . http_build_query($params));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);

    $response = curl_exec($ch);
    curl_close($ch);

    $data = json_decode($response, true);
    return $data['result'] ?? [];
}

/**
 * Get last processed update ID from file
 */
function getLastUpdateId(): int
{
    $file = __DIR__ . '/.telegram_offset';
    if (file_exists($file)) {
        return (int) file_get_contents($file);
    }
    return 0;
}

/**
 * Save last processed update ID to file
 */
function saveLastUpdateId(int $updateId): void
{
    $file = __DIR__ . '/.telegram_offset';
    file_put_contents($file, (string) $updateId);
}

/**
 * Process pending Telegram callback queries using polling
 */
function processTelegramCallbacks(string $apiKey, string $telegramBotToken, string $configFile): void
{
    echo "Checking for pending Telegram callbacks...\n";

    $offset = getLastUpdateId() + 1;
    $updates = getTelegramUpdates($telegramBotToken, $offset);

    if (empty($updates)) {
        echo "No pending callbacks found.\n\n";
        return;
    }

    $maxUpdateId = $offset - 1;
    $projects = parseYamlConfig($configFile);

    foreach ($updates as $update) {
        $updateId = $update['update_id'];
        $maxUpdateId = max($maxUpdateId, $updateId);

        if (!isset($update['callback_query'])) {
            continue;
        }

        $callbackQuery = $update['callback_query'];
        $callbackData = $callbackQuery['data'] ?? '';
        $callbackId = $callbackQuery['id'] ?? '';
        $chatId = $callbackQuery['message']['chat']['id'] ?? '';

        // Parse callback data (format: "remove_keys:project_id")
        if (strpos($callbackData, 'remove_keys:') === 0) {
            $projectId = substr($callbackData, strlen('remove_keys:'));
            $projectName = $projects[$projectId]['name'] ?? $projectId;

            echo "Processing callback: Remove keys for project '{$projectName}'...\n";

            // Remove all API keys
            $removedKeys = removeAllProjectApiKeys($apiKey, $projectId, $projectName);

            // Answer callback query
            $answerUrl = "https://api.telegram.org/bot{$telegramBotToken}/answerCallbackQuery";
            $ch = curl_init($answerUrl);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query([
                    'callback_query_id' => $callbackId,
                    'text' => 'API keys removal completed!',
                    'show_alert' => true,
                ]),
                CURLOPT_RETURNTRANSFER => true,
            ]);
            curl_exec($ch);
            curl_close($ch);

            // Send confirmation message
            if (!empty($removedKeys)) {
                $keysList = implode(', ', $removedKeys);
                $message = "✅ Successfully removed " . count($removedKeys) . " API keys from project '{$projectName}':\n{$keysList}";
            } else {
                $message = "ℹ️ No API keys found to remove for project '{$projectName}'.";
            }

            sendTelegramAlert($telegramBotToken, (string) $chatId, $message, 'info');
        }
    }

    // Save the last processed update ID
    saveLastUpdateId($maxUpdateId);
    echo "Processed " . count($updates) . " update(s).\n\n";
}

// Run the monitor (polling mode - no webhook required)
try {
    // First, process any pending Telegram button clicks
    processTelegramCallbacks($apiKey, $telegramBotToken, $configFile);

    // Then run the cost monitor
    runMonitor($apiKey, $configFile, $telegramBotToken, $telegramChatId);
    echo "\n✅ Monitoring completed successfully.\n";
} catch (Exception $e) {
    echo "\n❌ Error: " . $e->getMessage() . "\n";
    exit(1);
}
