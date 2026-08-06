<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/embedding.php';
require_once __DIR__ . '/../vendor/autoload.php';

final class RAGPipeline
{
    public const FALLBACK_ANSWER =
        "I'm sorry, but I can only assist with questions related to this application. Please ask a relevant question, and I'll be happy to help.";

    public const UNRELATED_ANSWER =
        "I'm sorry, but I can only assist with questions related to this application. Please ask a relevant question, and I'll be happy to help.";

    public const ASSISTANCE_FOOTER =
        "\n\nNeed More Assistance?\n\n" .
        "If you need project-specific guidance, technical consultation, customized solutions, implementation support, pricing details, or information beyond our verified knowledge base, please contact our team.\n\n" .
        "📧 Email: info@aahasolutions.com\n\n" .
        "Our experts will be happy to assist you.";

    public static function extractText(string $filePath, ?string $fileType = null): string
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException('Knowledge-base file is not readable.');
        }

        $type = strtolower($fileType ?? pathinfo($filePath, PATHINFO_EXTENSION));
        $text = match ($type) {
            'txt', 'md' => file_get_contents($filePath),
            'csv' => self::parseCsv($filePath),
            'docx' => self::parseDocx($filePath),
            'pdf' => self::parsePdf($filePath),
            default => throw new RuntimeException('Unsupported knowledge-base file type.'),
        };

        if (!is_string($text) || trim($text) === '') {
            throw new RuntimeException('Knowledge-base file contains no readable text.');
        }

        return self::normalizeText($text);
    }

    /**
     * Split a document into section-aware, overlapping chunks.
     *
     * @return list<array{section: string, content: string}>
     */
    public static function chunkDocument(
        string $text,
        int $chunkSize = 2000,
        int $overlap = CHUNK_OVERLAP
    ): array {
        $text = self::normalizeText($text);
        $lines = preg_split('/\n/u', $text) ?: [];
        $sections = [];
        $currentTitle = 'Company profile';
        $currentLines = [];

        $flush = static function () use (&$sections, &$currentLines, &$currentTitle): void {
            $body = trim(implode("\n", $currentLines));
            if ($body !== '') {
                $sections[] = [
                    'title' => mb_substr(trim($currentTitle), 0, 255),
                    'body' => $body,
                ];
            }
            $currentLines = [];
        };

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '' && preg_match('/^[=\-_]{4,}$/u', $trimmed) === 1) {
                continue;
            }

            if ($trimmed !== '' && self::looksLikeHeading($trimmed)) {
                $flush();
                $currentTitle = self::cleanHeading($trimmed);
                continue;
            }

            $currentLines[] = rtrim($line);
        }
        $flush();

        $chunks = [];
        foreach ($sections as $section) {
            $title = $section['title'];
            if (!self::isFactualSection($title)) {
                continue;
            }
            $prefix = $title !== '' ? $title . "\n" : '';
            $bodyLimit = max(240, $chunkSize - mb_strlen($prefix));

            foreach (self::slidingWindows($section['body'], $bodyLimit, $overlap) as $window) {
                $content = trim($prefix . trim($window));
                if ($content !== '') {
                    $chunks[] = [
                        'section' => $title,
                        'content' => $content,
                    ];
                }
            }
        }

        return $chunks;
    }

    /**
     * Backwards-compatible content-only chunker.
     *
     * @return list<string>
     */
    public static function chunkText(
        string $text,
        int $chunkSize = CHUNK_SIZE,
        int $overlap = CHUNK_OVERLAP
    ): array {
        return array_map(
            static fn (array $chunk): string => $chunk['content'],
            self::chunkDocument($text, $chunkSize, $overlap)
        );
    }

    /**
     * @param list<float> $left
     * @param list<float> $right
     */
    public static function cosineSimilarity(array $left, array $right): float
    {
        if ($left === [] || count($left) !== count($right)) {
            return 0.0;
        }

        $dot = 0.0;
        $leftNorm = 0.0;
        $rightNorm = 0.0;
        foreach ($left as $index => $value) {
            $other = $right[$index];
            $dot += $value * $other;
            $leftNorm += $value * $value;
            $rightNorm += $other * $other;
        }

        if ($leftNorm <= 0.0 || $rightNorm <= 0.0) {
            return 0.0;
        }

        return $dot / (sqrt($leftNorm) * sqrt($rightNorm));
    }

    /**
     * Hybrid retrieval combines semantic vectors with a lexical score. When the
     * embedding model is temporarily unavailable, lexical retrieval still gives
     * the generator grounded company evidence instead of silently hallucinating.
     *
     * @param list<float>|null $queryEmbedding
     * @return list<array{
     *   content: string,
     *   filename: string,
     *   source_label: string,
     *   section: string,
     *   score: float,
     *   vector_score: float,
     *   lexical_score: float,
     *   retrieval: string
     * }>
     */
    public static function retrieve(
        PDO $pdo,
        string $question,
        ?array $queryEmbedding,
        int $topK = TOP_K
    ): array {
        $statement = $pdo->prepare(
            "SELECT
                dc.chunk_content,
                dc.section_title,
                d.filename,
                d.source_label,
                e.embedding
             FROM document_chunks dc
             JOIN documents d ON d.id = dc.document_id
             LEFT JOIN embeddings e
                ON e.chunk_id = dc.id
                AND e.model = ?"
        );
        $statement->execute([EMBED_MODEL]);
        $rows = $statement->fetchAll();
        if ($rows === []) {
            return [];
        }

        $ranked = [];
        foreach ($rows as $row) {
            $lexical = self::lexicalScore(
                $question,
                (string) $row['section_title'] . "\n" . (string) $row['chunk_content']
            );

            $vector = 0.0;
            $hasVector = false;
            if ($queryEmbedding !== null && is_string($row['embedding']) && $row['embedding'] !== '') {
                try {
                    $stored = json_decode($row['embedding'], true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException $exception) {
                    $stored = null;
                }

                if (is_array($stored) && count($stored) === count($queryEmbedding)) {
                    $stored = array_map('floatval', $stored);
                    $vector = max(0.0, self::cosineSimilarity($queryEmbedding, $stored));
                    $hasVector = true;
                }
            }

            $weight = $hasVector ? VECTOR_WEIGHT : 0.0;
            $score = ($vector * $weight) + ($lexical * (1.0 - $weight));

            $sectionUpper = mb_strtoupper((string) $row['section_title']);

            $isLocationQuery = preg_match('/\b(where|location|locations|office|offices|located|address|presence|headquarters|situated|based|puducherry|uk|london|india)\b/i', $question) === 1;
            if ($isLocationQuery) {
                if (str_contains($sectionUpper, 'GLOBAL PRESENCE') || str_contains($sectionUpper, 'LOCATIONS') || str_contains($sectionUpper, 'LOCATION') || str_contains($sectionUpper, 'CONTACT')) {
                    $score += 0.30;
                }
            }

            $isFounderQuery = preg_match('/\b(founder|anita|aroulradjy|established|started|history|when|who)\b/i', $question) === 1;
            if ($isFounderQuery) {
                if (str_contains($sectionUpper, 'FOUNDER') || str_contains($sectionUpper, 'HISTORY') || str_contains($sectionUpper, 'ABOUT AAHA')) {
                    $score += 0.30;
                }
            }

            $isServiceQuery = preg_match('/\b(service|services|offer|offers|provide|provides|development|solutions|app|mobile|cloud|custom|ecommerce|rag|chatbot|ai|iot|qa|blockchain)\b/i', $question) === 1;
            if ($isServiceQuery) {
                if (str_contains($sectionUpper, 'SERVICES') || str_contains($sectionUpper, 'OVERVIEW') || str_contains($sectionUpper, 'ABOUT AAHA')) {
                    $score += 0.25;
                }
            }

            $isTechQuery = preg_match('/\b(technology|technologies|stack|skill|skills|tech|php|react|python|node|java|net|aws|azure|flutter|mysql|frontend|backend|database|cms)\b/i', $question) === 1;
            if ($isTechQuery) {
                if (
                    str_contains($sectionUpper, 'TECHNOLOGY') ||
                    str_contains($sectionUpper, 'EXPERTISE') ||
                    str_contains($sectionUpper, 'FRONTEND') ||
                    str_contains($sectionUpper, 'BACKEND') ||
                    str_contains($sectionUpper, 'MOBILE') ||
                    str_contains($sectionUpper, 'DATABASE') ||
                    str_contains($sectionUpper, 'CLOUD') ||
                    str_contains($sectionUpper, 'CMS') ||
                    str_contains($sectionUpper, 'OTHERS')
                ) {
                    $score += 0.50;
                }
            }

            $isContactQuery = preg_match('/\b(contact|email|phone|call|reach|number|website|mail|details)\b/i', $question) === 1;
            if ($isContactQuery) {
                if (str_contains($sectionUpper, 'CONTACT') || str_contains($sectionUpper, 'ABOUT AAHA')) {
                    $score += 0.30;
                }
            }

            $ranked[] = [
                'content' => (string) $row['chunk_content'],
                'filename' => (string) $row['filename'],
                'source_label' => (string) $row['source_label'],
                'section' => (string) $row['section_title'],
                'score' => $score,
                'vector_score' => $vector,
                'lexical_score' => $lexical,
                'retrieval' => $hasVector ? 'hybrid' : 'lexical',
            ];
        }

        usort(
            $ranked,
            static fn (array $a, array $b): int => $b['score'] <=> $a['score']
        );

        if ($ranked === [] || $ranked[0]['score'] < MIN_RELEVANCE_SCORE) {
            return [];
        }

        $selected = [];
        $seenContent = [];
        foreach ($ranked as $candidate) {
            if ($candidate['score'] < MIN_RELEVANCE_SCORE * 0.7) {
                continue;
            }

            $fingerprint = hash('sha256', self::normalizeForSearch($candidate['content']));
            if (isset($seenContent[$fingerprint])) {
                continue;
            }
            $seenContent[$fingerprint] = true;
            $selected[] = $candidate;

            if (count($selected) >= $topK) {
                break;
            }
        }

        return $selected;
    }

    /**
     * @param list<array{
     *   content: string,
     *   filename: string,
     *   source_label: string,
     *   section: string,
     *   score: float,
     *   vector_score: float,
     *   lexical_score: float,
     *   retrieval: string
     * }> $chunks
     * @param list<array{sender: string, message: string}> $history
     */
    public static function generateAnswer(string $question, array $chunks, array $history = []): string
    {
        if ($chunks === []) {
            return self::FALLBACK_ANSWER;
        }

        $evidenceText = '';
        foreach ($chunks as $index => $chunk) {
            $evidenceText .= '[Section: ' . $chunk['section'] . ']' . "\n" . $chunk['content'] . "\n\n";
        }

        $system = <<<'PROMPT'
You are the official AAHA Solutions AI Assistant.

Answer with a warm, concise, natural, professional tone. Use only facts present in the RETRIEVED INFORMATION supplied with the user request.

CRITICAL KNOWLEDGE BASE & ASSISTANCE RULES:
- You ONLY answer questions related to AAHA Solutions, its services, products, company information, careers, or the uploaded knowledge base.
- If the query is off-topic/unrelated, DO NOT invent or fabricate an answer. Instead, reply EXACTLY with:
"I'm sorry, but I can only assist with questions related to this application. Please ask a relevant question, and I'll be happy to help."
- If the requested information is NOT available in the verified RETRIEVED INFORMATION / knowledge base, DO NOT invent or fabricate an answer. Instead, reply EXACTLY with:
"I'm sorry, but I can only assist with questions related to this application. Please ask a relevant question, and I'll be happy to help."
- Never generate incorrect or fabricated information.
- Keep main factual responses clean, concise, and professional without hardcoding sales contact sign-offs.

CRITICAL ANSWER FORMATTING RULES:
- State facts directly as the AAHA Solutions AI Assistant.
- NEVER mention "JSON", "JSON data", "evidence", "evidence section", "retrieved evidence", "provided data", "section", "chunks", "context", "documents", "knowledge base", "source text", or "according to the evidence".
- NEVER include meta-explanations like "This information can be found in...", "As stated in...", "Which states...", "According to...", or "The evidence shows...".
- Provide ONLY the direct, clean answer to the user's question without any structural citations or quote references.
- Never invent names, prices, timelines, certifications, clients, guarantees, or technical capabilities.
- Do not claim that you searched the web.
- Answer in the same language as the user's question when practical.
- Prefer short paragraphs and bullet points when listing several items.
- Do not use asterisks (*) anywhere in your response.
- When answering questions about AAHA Solutions' offices, locations, or global presence, display the full verified office address details:
  - India - Puducherry Office: No.27, 3rd Cross Road, Brindavan Colony, Puducherry - 605013, India.
  - United Kingdom - London/UK Office: 54 Holly Hill Road, DA8 1QD, Erith, Kent.
  - United States: Coming Soon / Future Expansion.
  - Primary Location: Puducherry, India, with presence in the UK.
- When answering questions about AAHA Solutions' technology stack, technology expertise, or technologies worked with, display the verified technologies categorized clearly by domain:
  - Frontend: HTML5, CSS3, JavaScript, React
  - Backend: Java, PHP, .NET, Python, Node.js
  - Mobile: Android, iOS, Flutter, React Native
  - Database: MySQL, SQL Server, Oracle, SQLite
  - Cloud: AWS, Microsoft Azure
  - CMS: WordPress, Drupal
  - Others: Linux, Windows Server, DevOps, SharePoint
- When answering questions about AAHA Solutions' services, list the key services: Software Engineering, Enterprise Application Development, Cloud Consulting, Mobile & Web Application Development, AI-powered Solutions & RAG Chatbots, Digital Transformation, E-Commerce Solutions, IoT Solutions, Blockchain Development, and QA & Testing.
- When answering questions about industries served, list the verified industries: Healthcare, Education, Retail, Finance, Manufacturing, Logistics, Real Estate, E-Commerce, Insurance, Government, and Hospitality.
- Always include complete street addresses when asked about office locations.
PROMPT;

        $messages = [
            ['role' => 'system', 'content' => $system],
        ];

        foreach (array_slice($history, -HISTORY_LIMIT) as $item) {
            $role = $item['sender'] === 'user' ? 'user' : 'assistant';
            $content = mb_substr(trim($item['message']), 0, 1200);
            if ($content !== '') {
                $messages[] = ['role' => $role, 'content' => $content];
            }
        }

        $messages[] = [
            'role' => 'user',
            'content' =>
                "RETRIEVED INFORMATION:\n" . trim($evidenceText) .
                "\n\nUSER QUESTION:\n" . trim($question) .
                "\n\nAnswer directly and naturally. Do NOT mention JSON, evidence, sections, or meta explanations.",
        ];

        $rawAnswer = self::cleanAnswer(OllamaClient::chat($messages));
        if ($rawAnswer === self::FALLBACK_ANSWER || str_contains($rawAnswer, "can only assist with questions related to this application")) {
            return self::FALLBACK_ANSWER;
        }
        if ($rawAnswer === self::UNRELATED_ANSWER || str_contains($rawAnswer, "can only assist with questions related to this application")) {
            return self::UNRELATED_ANSWER;
        }

        $rawAnswer = preg_replace('/\s*For more information or project-specific assistance, please contact us at info@aahasolutions\.com\.?/i', '', $rawAnswer) ?? $rawAnswer;
        $rawAnswer = preg_replace('/\s*For more information[^\n]*info@aahasolutions\.com\.?/i', '', $rawAnswer) ?? $rawAnswer;
        $rawAnswer = trim($rawAnswer);

        if ($rawAnswer === '' || str_contains($rawAnswer, "couldn't find verified information")) {
            return self::FALLBACK_ANSWER;
        }

        if (!str_contains($rawAnswer, 'Need More Assistance?')) {
            $rawAnswer .= self::ASSISTANCE_FOOTER;
        }

        return $rawAnswer;
    }

    /**
     * @param list<array{
     *   content: string,
     *   filename: string,
     *   source_label: string,
     *   section: string,
     *   score: float,
     *   vector_score: float,
     *   lexical_score: float,
     *   retrieval: string
     * }> $chunks
     * @return list<array{label: string, section: string, filename: string, score: float}>
     */
    public static function publicSources(array $chunks): array
    {
        $sources = [];
        $seen = [];

        foreach ($chunks as $chunk) {
            $key = $chunk['filename'] . '|' . $chunk['section'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $sources[] = [
                'label' => $chunk['source_label'],
                'section' => $chunk['section'],
                'filename' => $chunk['filename'],
                'score' => round($chunk['score'], 3),
            ];
        }

        return $sources;
    }

    private static function cleanAnswer(string $answer): string
    {
        $answer = preg_replace('/<think>.*?<\/think>/is', '', $answer) ?? $answer;
        $answer = preg_replace('/^\s*(answer|response)\s*:\s*/i', '', $answer) ?? $answer;

        // Strip structural meta explanations (e.g. "This information can be found in the first evidence section of the provided JSON data, which states: ...")
        $answer = preg_replace('/\s*This information (?:can be|is) found in [^.\n]+[.\n]?/i', '', $answer) ?? $answer;
        $answer = preg_replace('/\s*According to [^.\n]+ (?:evidence|JSON|section)[^\n.]*[.\n]?/i', '', $answer) ?? $answer;
        $answer = preg_replace('/\s*As (?:stated|mentioned) in [^.\n]+ (?:JSON|evidence|section)[^\n.]*[.\n]?/i', '', $answer) ?? $answer;
        $answer = preg_replace('/,\s*which states:?\s*"[^"]*"/i', '.', $answer) ?? $answer;
        $answer = preg_replace('/\s*which states:?\s*"[^"]*"/i', '.', $answer) ?? $answer;
        $answer = preg_replace('/\(as stated in [^)]+\)/i', '', $answer) ?? $answer;

        $answer = str_replace(["\0", '*'], '', $answer);
        $answer = trim($answer);
        $unquoted = trim($answer, "\"' \t\n\r");

        if ($answer === '' || strcasecmp($unquoted, self::FALLBACK_ANSWER) === 0) {
            return self::FALLBACK_ANSWER;
        }

        if (strcasecmp($unquoted, self::UNRELATED_ANSWER) === 0) {
            return self::UNRELATED_ANSWER;
        }

        return mb_substr($answer, 0, 6000);
    }

    private static function normalizeText(string $text): string
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[ \t]+\n/u', "\n", $text) ?? $text;
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;
        return trim($text);
    }

    private static function looksLikeHeading(string $line): bool
    {
        if (str_starts_with($line, '#')) {
            return true;
        }
        return preg_match('/^\d+(?:\.\d+)*\.\s+[A-Z0-9]/u', $line) === 1;
    }

    private static function cleanHeading(string $heading): string
    {
        $heading = preg_replace('/^#+\s*/u', '', $heading) ?? $heading;
        $heading = trim($heading, " \t\n\r\0\x0B:");
        return preg_replace('/\s{2,}/u', ' ', $heading) ?? $heading;
    }

    /**
     * The supplied profile contains authoring instructions and canned greeting
     * scripts after the factual company sections. Those are behavior metadata,
     * not evidence, and would otherwise compete with real service sections.
     */
    private static function isFactualSection(string $section): bool
    {
        $section = mb_strtoupper($section);
        foreach ([
            'CONVERSATIONAL GREETINGS',
            'GREETING MESSAGES',
            'CONVERSATIONAL FAREWELLS',
            'GOODBYE MESSAGES',
            'IMPORTANT CHATBOT KNOWLEDGE-BASE RULE',
            'END OF KNOWLEDGE BASE',
        ] as $excluded) {
            if (str_contains($section, $excluded)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return list<string>
     */
    private static function slidingWindows(string $text, int $windowSize, int $overlap): array
    {
        $length = mb_strlen($text);
        if ($length <= $windowSize) {
            return [trim($text)];
        }

        $windows = [];
        $start = 0;
        while ($start < $length) {
            $remaining = $length - $start;
            if ($remaining <= $windowSize) {
                $windows[] = trim(mb_substr($text, $start));
                break;
            }

            $candidate = mb_substr($text, $start, $windowSize);
            $minimumCut = (int) floor($windowSize * 0.58);
            $cut = $windowSize;

            foreach (["\n\n", "\n", '. ', '; ', ' '] as $boundary) {
                $position = mb_strrpos($candidate, $boundary);
                if ($position !== false && $position >= $minimumCut) {
                    $cut = $position + mb_strlen($boundary);
                    break;
                }
            }

            $windows[] = trim(mb_substr($text, $start, $cut));
            $end = $start + $cut;
            $next = max($start + 1, $end - min($overlap, $cut - 1));

            while ($next < $end && preg_match('/\s/u', mb_substr($text, $next, 1)) !== 1) {
                $next++;
            }
            while ($next < $length && preg_match('/\s/u', mb_substr($text, $next, 1)) === 1) {
                $next++;
            }
            $start = max($start + 1, $next);
        }

        return array_values(array_filter($windows, static fn (string $item): bool => $item !== ''));
    }

    private static function lexicalScore(string $question, string $content): float
    {
        $queryTokens = array_values(array_unique(self::tokenize($question)));
        if ($queryTokens === []) {
            return 0.0;
        }

        $contentTokens = self::tokenize($content);
        $counts = array_count_values($contentTokens);
        $matched = 0;
        $frequency = 0.0;

        foreach ($queryTokens as $token) {
            $bestFrequency = 0;
            foreach (self::tokenVariants($token) as $variant) {
                $bestFrequency = max($bestFrequency, (int) ($counts[$variant] ?? 0));
            }
            if ($bestFrequency > 0) {
                $matched++;
                $frequency += min(3, $bestFrequency) / 3;
            }
        }

        $uniqueQueryCount = count($queryTokens);
        $coverage = $matched / max(1, $uniqueQueryCount);
        $frequencyScore = $frequency / max(1, $uniqueQueryCount);

        $normalizedContent = self::normalizeForSearch($content);
        $phraseBonus = 0.0;
        for ($index = 0, $last = count($queryTokens) - 1; $index < $last; $index++) {
            $pair = $queryTokens[$index] . ' ' . $queryTokens[$index + 1];
            if (str_contains($normalizedContent, $pair)) {
                $phraseBonus = 1.0;
                break;
            }
        }

        return min(1.0, ($coverage * 0.72) + ($frequencyScore * 0.18) + ($phraseBonus * 0.10));
    }

    /**
     * @return list<string>
     */
    private static function tokenize(string $text): array
    {
        $text = self::normalizeForSearch($text);
        $parts = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $stopWords = array_fill_keys([
            'a', 'an', 'and', 'are', 'as', 'at', 'be', 'by', 'can', 'do', 'does',
            'for', 'from', 'how', 'i', 'in', 'is', 'it', 'me', 'of', 'on', 'or',
            'our', 'the', 'their', 'they', 'this', 'to', 'us', 'what', 'when',
            'where', 'which', 'who', 'why', 'with', 'you', 'your', 'about',
            'please', 'tell', 'company',
        ], true);

        return array_values(array_filter(
            $parts,
            static fn (string $token): bool =>
                mb_strlen($token) >= 2 && !isset($stopWords[$token])
        ));
    }

    /**
     * Synonyms are alternatives for one original query token. They improve
     * recall without increasing the denominator and penalizing an exact match.
     *
     * @return list<string>
     */
    private static function tokenVariants(string $token): array
    {
        $synonyms = [
            'ceo' => ['founder'],
            'founder' => ['ceo'],
            'contact' => ['email', 'phone'],
            'email' => ['contact'],
            'phone' => ['contact'],
            'address' => ['office', 'offices', 'location'],
            'location' => ['office', 'offices', 'headquarters', 'located'],
            'located' => ['location', 'office', 'offices', 'headquarters'],
            'office' => ['offices', 'location', 'address'],
            'offices' => ['office', 'location', 'address'],
            'service' => ['services', 'development', 'solutions'],
            'services' => ['service', 'development', 'solutions'],
            'offer' => ['service', 'services'],
            'offers' => ['service', 'services'],
            'provide' => ['service', 'services'],
            'provides' => ['service', 'services'],
            'technology' => ['technologies', 'skills', 'stack', 'tech', 'frontend', 'backend'],
            'technologies' => ['technology', 'skills', 'stack', 'tech', 'frontend', 'backend'],
            'stack' => ['technology', 'technologies', 'skills', 'tech'],
            'chatbot' => ['rag', 'ai'],
            'cloud' => ['aws', 'azure'],
        ];

        return array_values(array_unique([
            $token,
            ...($synonyms[$token] ?? []),
        ]));
    }

    private static function normalizeForSearch(string $text): string
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private static function parseCsv(string $filePath): string
    {
        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('CSV file could not be opened.');
        }

        $lines = [];
        $headers = fgetcsv($handle);
        while (($row = fgetcsv($handle)) !== false) {
            $items = [];
            foreach ($row as $index => $value) {
                $label = isset($headers[$index]) ? trim((string) $headers[$index]) : 'Column ' . ($index + 1);
                $items[] = $label . ': ' . trim((string) $value);
            }
            $lines[] = implode(' | ', $items);
        }
        fclose($handle);
        return implode("\n", $lines);
    }

    private static function parseDocx(string $filePath): string
    {
        if (!class_exists(ZipArchive::class) || !class_exists(DOMDocument::class)) {
            throw new RuntimeException('PHP zip and DOM extensions are required for DOCX files.');
        }

        $archive = new ZipArchive();
        if ($archive->open($filePath) !== true) {
            throw new RuntimeException('DOCX file could not be opened.');
        }

        $xmlData = $archive->getFromName('word/document.xml');
        $archive->close();
        if (!is_string($xmlData)) {
            throw new RuntimeException('DOCX document content is missing.');
        }

        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML(
            $xmlData,
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            throw new RuntimeException('DOCX XML could not be parsed.');
        }

        $xpath = new DOMXPath($document);
        $paragraphNodes = $xpath->query('//*[local-name()="p"]');
        $paragraphs = [];
        if ($paragraphNodes !== false) {
            foreach ($paragraphNodes as $paragraph) {
                $textNodes = $xpath->query('.//*[local-name()="t"]', $paragraph);
                $value = '';
                if ($textNodes !== false) {
                    foreach ($textNodes as $textNode) {
                        $value .= $textNode->textContent;
                    }
                }
                if (trim($value) !== '') {
                    $paragraphs[] = trim($value);
                }
            }
        }
        return implode("\n\n", $paragraphs);
    }

    private static function parsePdf(string $filePath): string
    {
        try {
            $parser = new Smalot\PdfParser\Parser();
            return $parser->parseFile($filePath)->getText();
        } catch (Throwable $exception) {
            app_log('warning', 'pdf_parsing_failed', [
                'exception' => get_class($exception),
            ]);
            throw new RuntimeException('PDF text could not be extracted.', 0, $exception);
        }
    }
}
