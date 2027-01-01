<?php

namespace App\Services\Gemini;

/**
 * 送った内容ではなく、サービス・通信・設定（APIキーやモデル名）側の問題で使えないとき。
 * 直れば同じPDFを読めるので、取込みでは「処理済み」にせず次回やり直す。
 */
class GeminiUnavailableException extends GeminiException {}
