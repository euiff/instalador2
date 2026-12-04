<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use App\Models\Conexao;
use App\Models\CompanyDetail;
use App\Models\User;

class SendMessageController extends Controller
{
    private $apikey;
    private $urlapi;

    public function __construct()
    {
        // Obter o usuário administrador
        $adminUser = User::where('role_id', 1)->first();
        if ($adminUser) {
            // Obter os detalhes da empresa para o usuário administrador
            $companyDetail = CompanyDetail::where('user_id', $adminUser->id)->first();
            if ($companyDetail) {
                $this->apikey = $companyDetail->evolution_api_key;
                $this->urlapi = $companyDetail->evolution_api_url;
            }
        }
    }

    public function sendMessageWithoutAuth(Request $request)
    {
        $request->validate([
            'phone' => 'required|string',
            'message' => 'required|string',
            'user_id' => 'required|integer',
            'image' => 'nullable|string',
        ]);
    
        $phone = $request->input('phone');
        $message = $request->input('message');
        $user_id = $request->input('user_id');
        $image = $request->input('image');

        if (auth()->check()) {
            $authUser = auth()->user();
            if ((int) $authUser->role_id !== 1 && (int) $authUser->id !== (int) $user_id) {
                return response()->json(['error' => 'Não é permitido enviar usando a conexão de outro usuário.'], 403);
            }
        }
    
        // Buscar a conexão do usuário
        $conexao = Conexao::where('user_id', $user_id)->first();
        if (!$conexao) {
            Log::error('Conexão não encontrada para user_id: ' . $user_id);
            return response()->json(['error' => 'Conexão não encontrada.'], 404);
        }
    
        // Obter a versão da API configurada para o usuário
        $apiVersion = 'v1'; // padrão
        $companyDetails = \DB::table('company_details')->where('user_id', $user_id)->first();
        if ($companyDetails && isset($companyDetails->api_version)) {
            $apiVersion = $companyDetails->api_version;
        }
    
        $tokenid = $conexao->tokenid;
    
        // Formatar número de telefone
        $celular = preg_replace('/[^0-9]/', '', $phone);
        if (!str_starts_with($celular, '55')) {
            $celular = '55' . $celular;
        }
        if (strlen($celular) < 12 || strlen($celular) > 13) {
            return response()->json(['error' => 'Número de telefone inválido.'], 400);
        }
    
        $maxRetries = 3;
        $attempt = 0;
        $lastError = null;
    
        do {
            $attempt++;
            try {
                Log::info("Tentativa $attempt de enviar mensagem para $celular (API $apiVersion)");
    
                // Estrutura base da requisição
                if ($apiVersion === 'v2') {
                    $requestData = ['number' => $celular];
                    
                    if (!empty($image)) {
                            // Remove a barra inicial se existir
                            $caminhoImagem = ltrim($image, '/');
                            
                            // Monta a URL completa dinamicamente
                            $imageUrl = str_starts_with($image, 'http') 
                                ? $image 
                                : rtrim(env('APP_URL'), '/') . '/' . $caminhoImagem;
                            
                            $endpoint = '/message/sendMedia/Veetv_API' . $tokenid;
                            
                            $requestData = array_merge($requestData, [
                                'mediatype' => 'image',
                                'mimetype' => $this->getMimeType($imageUrl), // Atualizado para usar a URL completa
                                'caption' => $message,
                                'media' => $imageUrl,
                                'fileName' => basename($caminhoImagem) // Usa o caminho original sem barras
                            ]);
                            
                            Log::info('Preparando envio de mídia com APP_URL dinâmico', [
                                'image_url' => $imageUrl,
                                'mimetype' => $requestData['mimetype'],
                                'filename' => $requestData['fileName']
                            ]);
                        } else {
                        $endpoint = '/message/sendText/Veetv_API' . $tokenid;
                        $requestData['text'] = $message;
                    }
                } else {
                    // Versão v1 (padrão)
                    $requestData = [
                        'number' => $celular,
                        'options' => [
                            'delay' => 1200,
                            'presence' => 'composing',
                        ],
                    ];
    
                    if (!empty($image)) {
                            // Remove a barra inicial se existir
                            $caminhoImagem = ltrim($image, '/');
                            
                            // Monta a URL completa dinamicamente
                            $imageUrl = str_starts_with($image, 'http') 
                                ? $image 
                                : rtrim(env('APP_URL'), '/') . '/' . $caminhoImagem;
                            
                            $endpoint = '/message/sendMedia/Veetv_API' . $tokenid;
                            $requestData['mediaMessage'] = [
                                'mediatype' => 'image',
                                'media' => $imageUrl,
                                'caption' => $message,
                            ];
                            
                            Log::info('Preparando envio de mídia', [
                                'endpoint' => $endpoint,
                                'image_url' => $imageUrl
                            ]);
                        } else {
                        $endpoint = '/message/sendText/Veetv_API' . $tokenid;
                        $requestData['textMessage'] = ['text' => $message];
                    }
                }
    
                // Enviar requisição com timeout configurado
                $response = Http::withHeaders([
                    'Content-Type' => 'application/json',
                    'apikey' => $this->apikey,
                ])->withOptions([
                    'verify' => false,
                    'timeout' => 60, // 60 segundos de timeout
                    'connect_timeout' => 30, // 30 segundos para conexão
                ])->post($this->urlapi . $endpoint, $requestData);
    
                $result = $response->json();
                Log::info('Resposta completa da API:', $result);
    
                // Verificação baseada na versão da API
                if ($apiVersion === 'v2') {
                    if ($response->successful() && !isset($result['error'])) {
                        Log::info("Mensagem enviada com sucesso para $celular (API v2)");
                        return response()->json([
                            'success' => true,
                            'message' => 'Mensagem enviada com sucesso.',
                            'status' => 'sent'
                        ]);
                    }
                } else {
                    // Verificação para API v1
                    if ($response->successful()) {
                        $status = $result['status'] ?? null;
                        $messageId = $result['messageId'] ?? null;
    
                        if (in_array($status, ['200', 'PENDING', 'QUEUED', 'SENT']) || $messageId) {
                            Log::info("Mensagem enviada com sucesso para $celular (API v1)", [
                                'message_id' => $messageId,
                                'status' => $status
                            ]);
                            return response()->json([
                                'success' => true,
                                'message' => 'Mensagem enviada com sucesso.',
                                'message_id' => $messageId,
                                'status' => $status
                            ]);
                        }
                    }
                }
    
                $lastError = $result['error'] ?? $response->body() ?? 'Erro desconhecido';
                Log::warning("Tentativa $attempt falhou", ['error' => $lastError]);
    
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                $lastError = 'Timeout: ' . $e->getMessage();
                Log::warning("Timeout na tentativa $attempt para $celular");
            } catch (\Exception $e) {
                $lastError = $e->getMessage();
                Log::error("Erro na tentativa $attempt: " . $e->getMessage());
            }
    
            if ($attempt < $maxRetries) {
                sleep(5 * $attempt); // Backoff exponencial
            }
        } while ($attempt < $maxRetries);
    
        Log::error("Falha ao enviar mensagem após $maxRetries tentativas", [
            'phone' => $celular,
            'last_error' => $lastError,
            'api_version' => $apiVersion
        ]);
    
        return response()->json([
            'error' => true,
            'message' => 'Falha ao enviar mensagem após várias tentativas.',
            'last_error' => $lastError
        ], 500);
    }
    

    public function sendPixWithoutAuth(Request $request)
    {
        $request->validate([
            'phone' => 'required|string',
            'user_id' => 'required|integer',
            'pix_key' => 'nullable|string|max:255',
            'pix_name' => 'nullable|string|max:120',
            'pix_plan' => 'nullable|string|max:160',
            'pix_amount' => 'nullable|string|max:40',
            'pix_due' => 'nullable|string|max:20',
        ]);

        $userId = (int) $request->input('user_id');
        if (auth()->check()) {
            $authUser = auth()->user();
            if ((int) $authUser->role_id !== 1 && (int) $authUser->id !== $userId) {
                return response()->json(['error' => 'Não é permitido enviar usando a conexão de outro usuário.'], 403);
            }
        }

        $conexao = Conexao::where('user_id', $userId)->first();
        if (!$conexao) {
            return response()->json(['error' => 'Conexão não encontrada.'], 404);
        }

        $company = CompanyDetail::where('user_id', $userId)->first();
        $pixKey = trim((string) ($request->input('pix_key') ?: ($company->pix_manual ?? '')));
        if ($pixKey === '') {
            return response()->json(['error' => 'Chave PIX não configurada.'], 422);
        }

        $apiVersion = strtolower((string) ($company->api_version ?? 'v2'));
        if ($apiVersion !== 'v2') {
            return $this->sendPixTextFallback($request->input('phone'), $userId, $pixKey, 'Evolution API antiga.');
        }

        $celular = preg_replace('/[^0-9]/', '', (string) $request->input('phone'));
        if (!str_starts_with($celular, '55')) {
            $celular = '55' . $celular;
        }
        if (strlen($celular) < 12 || strlen($celular) > 13) {
            return response()->json(['error' => 'Número de telefone inválido.'], 400);
        }

        $pixKeyType = match ($this->detectPixKeyType($pixKey)) {
            'email' => 'E-mail',
            'phone' => 'Telefone',
            'cpf' => 'CPF',
            'cnpj' => 'CNPJ',
            default => 'Chave aleatória',
        };

        // A primeira mensagem já informa cliente, plano, valor e vencimento.
        // O cartão PIX deve apenas facilitar o pagamento, sem repetir a cobrança.
        $descriptionParts = [
            'Tipo de chave PIX: ' . $pixKeyType,
            '',
            'Toque em "Copiar chave Pix" para copiar a chave e pagar no aplicativo do seu banco.',
        ];

        // O payment_info/PIX nativo não é renderizado corretamente em algumas
        // combinações de Evolution/Baileys/WhatsApp. Usamos o botão nativo
        // CTA_COPY mantém a ação Copiar chave Pix quando o WhatsApp a suporta.
        // HTTP 200/201 e SERVER_ACK/PENDING não comprovam entrega ao cliente.
        $endpoint = '/message/sendButtons/Veetv_API' . $conexao->tokenid;
        $payload = [
            'number' => $celular,
            'title' => 'PIX para pagamento',
            'description' => mb_substr(implode("\n", $descriptionParts), 0, 600),
            'buttons' => [[
                'type' => 'copy',
                'displayText' => 'Copiar chave Pix',
                'copyCode' => $pixKey,
            ]],
        ];

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
                'apikey' => $this->apikey,
            ])->withOptions([
                'verify' => false,
                'timeout' => 30,
                'connect_timeout' => 15,
            ])->post(rtrim((string) $this->urlapi, '/') . $endpoint, $payload);

            $result = $response->json() ?: [];
            if ($response->successful() && !isset($result['error'])) {
                Log::info('Cartão PIX aceito pela Evolution API.', [
                    'user_id' => $userId,
                    'delivery_confirmed' => $this->isPixDeliveryConfirmed($result),
                ]);

                if ($this->isPixDeliveryConfirmed($result)) {
                    return response()->json([
                        'success' => true,
                        'delivery_confirmed' => true,
                        'message' => 'PIX com botão de copiar entregue.',
                        'data' => $result,
                    ]);
                }

                // O cartão pode aparecer só para o remetente. Disponibilizar a
                // mesma chave em texto mesmo quando a API aceita o botão.
                return $this->sendPixTextFallback(
                    $request->input('phone'),
                    $userId,
                    $pixKey,
                    'Cartão aceito pela API sem confirmação de entrega.'
                );
            }

            Log::warning('Evolution API recusou o botão Copiar chave Pix; usando fallback em texto.', [
                'user_id' => $userId,
                'http_status' => $response->status(),
                'response' => $response->body(),
            ]);

            return $this->sendPixTextFallback(
                $request->input('phone'),
                $userId,
                $pixKey,
                $result['error'] ?? $result['message'] ?? $response->body()
            );
        } catch (\Throwable $e) {
            Log::warning('Falha no botão Copiar chave Pix; usando fallback em texto.', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return $this->sendPixTextFallback($request->input('phone'), $userId, $pixKey, $e->getMessage());
        }
    }

    private function isPixDeliveryConfirmed(array $result): bool
    {
        $status = $result['status'] ?? null;
        if (!is_string($status) && !is_int($status)) {
            return false;
        }

        // Baileys: 2 = SERVER_ACK; somente 3/4/5 confirmam entrega/leitura.
        return in_array(strtoupper(trim((string) $status)), [
            'DELIVERY_ACK', 'READ', 'PLAYED', '3', '4', '5',
        ], true);
    }

    private function sendPixTextFallback($phone, int $userId, string $pixKey, ?string $reason = null)
    {
        $fallback = $this->sendMessageWithoutAuth(new Request([
            'phone' => (string) $phone,
            'user_id' => $userId,
            'message' => "Chave PIX:\n" . $pixKey,
        ]));

        if ($fallback->getStatusCode() < 400) {
            Log::info('Fallback PIX em texto enviado.', [
                'user_id' => $userId,
                'reason' => $reason,
            ]);

            return response()->json([
                'success' => true,
                'fallback' => true,
                'delivery_confirmed' => false,
                'message' => 'Chave PIX encaminhada em texto.',
            ]);
        }

        return response()->json([
            'error' => 'Não foi possível encaminhar a chave PIX em texto.',
            'fallback_error' => $fallback->getContent(),
            'reason' => $reason,
        ], 502);
    }

    private function detectPixKeyType(string $key): string
    {
        $value = trim($key);
        if (filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return 'email';
        }
        if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[1-5][0-9a-fA-F]{3}-[89abAB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}$/', $value)) {
            return 'random';
        }

        $digits = preg_replace('/\D+/', '', $value) ?? '';
        if (preg_match('/^\+?55\s*\(?\d{2}\)?[\s.-]*9?\d{4}[\s.-]*-?\d{4}$/', $value)
            || preg_match('/^\(\d{2}\)\s*9?\d{4}-\d{4}$/', $value)) {
            return 'phone';
        }
        if (strlen($digits) === 11 && $this->isValidCpf($digits)) {
            return 'cpf';
        }
        if (strlen($digits) === 14 && $this->isValidCnpj($digits)) {
            return 'cnpj';
        }
        if (str_starts_with($value, '+') || str_starts_with($digits, '55') || in_array(strlen($digits), [10, 11, 12, 13], true)) {
            return 'phone';
        }
        return 'random';
    }

    private function normalizePixKey(string $key, string $keyType): string
    {
        $key = trim($key);
        if (in_array($keyType, ['cpf', 'cnpj'], true)) {
            return preg_replace('/\D+/', '', $key) ?? $key;
        }
        if ($keyType === 'phone') {
            $digits = preg_replace('/\D+/', '', $key) ?? '';
            if (!str_starts_with($digits, '55')) {
                $digits = '55' . $digits;
            }
            return '+' . $digits;
        }
        return $key;
    }

    private function isValidCpf(string $cpf): bool
    {
        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) return false;
        for ($t = 9; $t < 11; $t++) {
            $sum = 0;
            for ($c = 0; $c < $t; $c++) $sum += ((int) $cpf[$c]) * (($t + 1) - $c);
            $digit = ((10 * $sum) % 11) % 10;
            if ((int) $cpf[$t] !== $digit) return false;
        }
        return true;
    }

    private function isValidCnpj(string $cnpj): bool
    {
        if (strlen($cnpj) !== 14 || preg_match('/^(\d)\1{13}$/', $cnpj)) return false;
        $calc = function(string $base, array $weights): int {
            $sum = 0;
            foreach ($weights as $i => $w) $sum += ((int) $base[$i]) * $w;
            $r = $sum % 11;
            return $r < 2 ? 0 : 11 - $r;
        };
        if ((int) $cnpj[12] !== $calc($cnpj, [5,4,3,2,9,8,7,6,5,4,3,2])) return false;
        if ((int) $cnpj[13] !== $calc($cnpj, [6,5,4,3,2,9,8,7,6,5,4,3,2])) return false;
        return true;
    }

    public function sendMedia(Request $request)
    {
        $request->validate([
            'phone' => 'required|string',
            'message' => 'nullable|string',
            'user_id' => 'required|integer',
            'image' => 'nullable|string',
            'media' => 'nullable|string',
        ]);

        $media = $request->input('image') ?: $request->input('media');
        if (!$media) {
            return response()->json(['error' => 'Informe a URL ou caminho da mídia.'], 422);
        }

        $forward = new Request([
            'phone' => $request->input('phone'),
            'message' => $request->input('message', ''),
            'user_id' => $request->input('user_id'),
            'image' => $media,
        ]);

        return $this->sendMessageWithoutAuth($forward);
    }

    // Função auxiliar para determinar o tipo MIME do arquivo
    private function getMimeType($filePath)
    {
        $extension = pathinfo($filePath, PATHINFO_EXTENSION);
        switch (strtolower($extension)) {
            case 'jpg':
            case 'jpeg':
                return 'image/jpeg';
            case 'png':
                return 'image/png';
            case 'gif':
                return 'image/gif';
            case 'pdf':
                return 'application/pdf';
            default:
                return 'application/octet-stream';
        }
    }
}
