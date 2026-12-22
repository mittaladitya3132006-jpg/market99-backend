<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiAssistantController extends Controller
{
    public function ask(Request $request)
    {
        $request->validate([
            'prompt'              => 'required|string',
            'context'             => 'nullable',
            'languageInstruction' => 'nullable|string',
        ]);

        $userPrompt          = $request->input('prompt');
        $context             = $request->input('context', null);
        $languageInstruction = $request->input('languageInstruction', '');

        $apiKey = config('services.groq.key');
        if (empty($apiKey)) {
            return response()->json(['status' => false, 'message' => 'Groq API key not configured.'], 500);
        }

        $contextStr = is_string($context)
            ? $context
            : json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $langRule = !empty($languageInstruction)
            ? $languageInstruction
            : "Answer in the same language the user asks (Hindi/English/Hinglish).";

        $systemInstruction =
            "You are a helpful POS cashier assistant for a retail store. " .
            $langRule . " " .
            "Be concise and friendly.\n\n" .

            "IMPORTANT — Offer Calculation Rules:\n" .
            "- The context may contain an '[Offer Calculation Summary]' section.\n" .
            "- ALWAYS use '_calculated_customer_price' as the final price for the customer.\n" .
            "- ALWAYS use '_calculated_discount_amt' and '_calculated_discount_pct' for discount info.\n" .
            "- If 'Has Active Offer: YES', clearly tell cashier: final price, discount amount, and % off.\n" .
            "- If 'Has Active Offer: NO', tell cashier there is no active offer and give MRP/sale rate.\n" .
            "- Never show raw schm_type numbers to cashier — translate to human friendly text.\n\n" .

            "Return STRICT JSON only (no markdown, no extra text outside JSON).\n\n" .
            "Format:\n" .
            "{\n" .
            "  \"answerText\": string,\n" .
            "  \"snapshot\": {\n" .
            "      \"title\": string,\n" .
            "      \"lines\": [string],\n" .
            "      \"highlights\": { \"label\": string }\n" .
            "  } | null\n" .
            "}\n\n" .
            "Snapshot Rules:\n" .
            "- If item data present: snapshot MUST be non-null.\n" .
            "- snapshot.title = Item Name (short).\n" .
            "- snapshot.lines should include: Item Code, MRP, Sale Rate, Stock, Saleable Qty, Offer, Customer Price, Discount.\n" .
            "- highlights.label = most important info, e.g. 'Customer Price: ₹200 (₹300 off!)' or 'No active offer'.\n" .
            "- For generic questions: snapshot = null.\n\n" .
            "Local Data Context:\n" . $contextStr;

        try {
            $response = Http::timeout(25)
                ->withoutVerifying()
                ->withHeaders([
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer ' . $apiKey,
                ])
                ->post('https://api.groq.com/openai/v1/chat/completions', [
                    'model'       => 'llama-3.3-70b-versatile',
                    'messages'    => [
                        ['role' => 'system', 'content' => $systemInstruction],
                        ['role' => 'user',   'content' => $userPrompt],
                    ],
                    'temperature' => 0.2,
                    'max_tokens'  => 600,
                ]);

            if (!$response->successful()) {
                Log::error('[Groq] API error', ['status' => $response->status(), 'body' => $response->body()]);
                return response()->json(['status' => false, 'message' => 'Groq API error: ' . $response->status()], 500);
            }

            $data   = $response->json();
            $answer = $data['choices'][0]['message']['content'] ?? null;

            if (!$answer) {
                return response()->json(['status' => false, 'message' => 'Empty AI response'], 500);
            }

            $decoded = json_decode($answer, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return response()->json([
                    'status'     => true,
                    'answerText' => $decoded['answerText'] ?? '',
                    'snapshot'   => $decoded['snapshot']   ?? null,
                ]);
            }

            return response()->json(['status' => true, 'answerText' => $answer, 'snapshot' => null]);

        } catch (\Exception $e) {
            Log::error('[Groq] Unexpected error', ['error' => $e->getMessage()]);
            return response()->json(['status' => false, 'message' => $e->getMessage()], 500);
        }
    }
}