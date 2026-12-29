<?php
/**
 * Tests for AI Providers, Prompt_Builder, Description_Queue, and Settings migration
 * (bugs B17–B22, B24–B27).
 *
 * @package Moshia
 */

declare( strict_types = 1 );

use Moshia\Claude_Provider;
use Moshia\Description_Queue;
use Moshia\Gemini_Provider;
use Moshia\OpenAI_Provider;
use Moshia\Prompt_Builder;
use Moshia\Settings;

final class AIProvidersAndQueueTest extends Moshia_Base_TestCase {

    protected function setUp(): void {
        Moshia_Test_State::reset();
    }

    private function sampleSuccessJson( bool $known = true, array $uncertain = [] ): string {
        return (string) json_encode( [
            'is_known'          => $known,
            'long_description'  => '<p><strong>Samsung QLED TV</strong> brings vivid colour.</p><ul><li>Display: 55"</li></ul>',
            'short_description' => 'Vivid 55-inch QLED smart television.',
            'slug'              => 'samsung-55-qled-tv',
            'brand'             => 'Samsung',
            'meta_description'  => 'Shop the Samsung 55-inch QLED TV with vivid picture quality.',
            'focus_keyword'     => 'Samsung 55 QLED TV',
            'attributes'        => [
                [ 'label' => 'Display', 'value' => '55-inch QLED' ],
                [ 'label' => 'Resolution', 'value' => '4K UHD' ],
            ],
            'uncertain_fields'  => $uncertain,
        ] );
    }

    public function testB17PerProviderModelsAndMigrationFromV100(): void {
        // Simulate v1.0.0 user who had Gemini model saved in shared mosh_ai_model.
        update_option( 'mosh_ai_provider', 'openai' );
        update_option( 'mosh_ai_model', 'gemini-3-flash-preview' );

        Settings::maybe_migrate();

        // Gemini keeps its migrated model; OpenAI and Claude get their own valid defaults (NOT Gemini's!).
        $this->assertSame( 'gemini-3-flash-preview', Description_Queue::get_model_for_provider( 'gemini' ) );
        $this->assertSame( 'gpt-5-mini', Description_Queue::get_model_for_provider( 'openai' ) );
        $this->assertSame( 'claude-haiku-5-5', Description_Queue::get_model_for_provider( 'claude' ) );
        $this->assertSame( MOSHIA_VERSION, get_option( 'mosh_db_version' ) );
    }

    public function testB18MigrationHealsRetiredClaudeHaiku35(): void {
        update_option( 'mosh_ai_provider', 'claude' );
        update_option( 'mosh_ai_model', 'claude-haiku-3-5' );

        Settings::maybe_migrate();

        $this->assertSame( 'claude-haiku-5-5', Description_Queue::get_model_for_provider( 'claude' ) );
    }

    public function testB19OpenAIReasoningModelUsesMaxCompletionTokensWithoutTemperature(): void {
        Moshia_Test_State::$http_responses[] = [
            'response' => [ 'code' => 200 ],
            'body'     => (string) json_encode( [
                'choices' => [
                    [ 'message' => [ 'content' => $this->sampleSuccessJson() ] ],
                ],
            ] ),
        ];

        $provider = new OpenAI_Provider( 'sk-test', 'gpt-5-mini' );
        $res      = $provider->generate(
            [ 'name' => 'Samsung QLED TV', 'variant' => '55"', 'price' => '450000.00' ],
            Prompt_Builder::context_from_options()
        );

        $this->assertSame( '', $res['error_code'] );
        $this->assertNotEmpty( $res['long_description'] );

        $sent = json_decode( (string) Moshia_Test_State::$http_requests[0]['args']['body'], true );
        $this->assertSame( 2048, $sent['max_completion_tokens'] );
        $this->assertSame( 'low', $sent['reasoning_effort'] );
        $this->assertFalse( array_key_exists( 'max_tokens', $sent ), 'Should not send deprecated max_tokens' );
        $this->assertFalse( array_key_exists( 'temperature', $sent ), 'Reasoning models must not send custom temperature' );
        // B26: OpenAI must receive the full category-aware prompt too.
        $this->assertStringContainsString( 'Tasting Notes', $sent['messages'][1]['content'] );
    }

    public function testB19OpenAIStandardModelIncludesTemperature(): void {
        Moshia_Test_State::$http_responses[] = [
            'response' => [ 'code' => 200 ],
            'body'     => (string) json_encode( [
                'choices' => [
                    [ 'message' => [ 'content' => $this->sampleSuccessJson() ] ],
                ],
            ] ),
        ];

        $provider = new OpenAI_Provider( 'sk-test', 'gpt-4o-mini' );
        $provider->generate( [ 'name' => 'Test', 'variant' => '', 'price' => '100' ], Prompt_Builder::context_from_options() );

        $sent = json_decode( (string) Moshia_Test_State::$http_requests[0]['args']['body'], true );
        $this->assertSame( 1024, $sent['max_completion_tokens'] );
        $this->assertSame( 0.7, $sent['temperature'] );
        $this->assertFalse( array_key_exists( 'reasoning_effort', $sent ) );
    }

    public function testB20AndB22Http400NotMislabelledAsAuthAndCanonicalErrorCodes(): void {
        // Gemini HTTP 400 INVALID_ARGUMENT (bad parameter, NOT auth error).
        Moshia_Test_State::$http_responses[] = [
            'response' => [ 'code' => 400 ],
            'body'     => (string) json_encode( [
                'error' => [ 'status' => 'INVALID_ARGUMENT', 'message' => 'Unsupported parameter foo' ],
            ] ),
        ];
        $gemini = new Gemini_Provider( 'AIza-test', 'gemini-3.5-flash-lite', 'low' );
        $r1     = $gemini->generate( [ 'name' => 'TV', 'variant' => '', 'price' => '100' ], Prompt_Builder::context_from_options() );
        $this->assertSame( 'bad_request', $r1['error_code'] );

        // Gemini daily quota exhaustion -> canonical 'quota_daily'.
        Moshia_Test_State::$http_responses[] = [
            'response' => [ 'code' => 429 ],
            'body'     => (string) json_encode( [
                'error' => [ 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'GenerateRequestsPerDayPerProject exceeded' ],
            ] ),
        ];
        $r2 = $gemini->generate( [ 'name' => 'TV', 'variant' => '', 'price' => '100' ], Prompt_Builder::context_from_options() );
        $this->assertSame( 'quota_daily', $r2['error_code'] );

        // Claude 401 -> 'auth'; 404 -> 'model_not_found'.
        Moshia_Test_State::$http_responses[] = [
            'response' => [ 'code' => 401 ],
            'body'     => (string) json_encode( [ 'error' => [ 'type' => 'authentication_error', 'message' => 'invalid x-api-key' ] ] ),
        ];
        $claude = new Claude_Provider( 'sk-ant-bad', 'claude-haiku-5-5' );
        $r3     = $claude->generate( [ 'name' => 'TV', 'variant' => '', 'price' => '100' ], Prompt_Builder::context_from_options() );
        $this->assertSame( 'auth', $r3['error_code'] );
    }

    public function testB25EmptyIndustryDefaultsCleanly(): void {
        update_option( 'mosh_industry', '' );
        update_option( 'mosh_tone', 'invalid-tone' );
        update_option( 'mosh_desc_length', 'huge' );

        $ctx    = Prompt_Builder::context_from_options();
        $system = Prompt_Builder::system_prompt( $ctx );

        $this->assertSame( 'retail store', $ctx['industry'] );
        $this->assertSame( 'professional', $ctx['tone'] );
        $this->assertSame( 'medium', $ctx['length'] );
        $this->assertStringContainsString( 'for a retail store.', $system );
        $this->assertStringNotContainsString( 'for a .', $system );
    }

    public function testB21B24B27ActionSchedulerQueueAttributesUncertainAndForceRegenerate(): void {
        update_option( 'mosh_ai_provider', 'claude' );
        update_option( 'mosh_anthropic_api_key', 'sk-ant-live' );

        $product = new WC_Product_Simple();
        $product->set_name( 'Local Herbal Tea' );
        $product->set_regular_price( '3500.00' );
        $product->set_sku( 'PAI-0001' );
        $attr = new WC_Product_Attribute();
        $attr->set_name( Description_Queue::VARIANT_ATTR_KEY );
        $attr->set_options( [ '250g' ] );
        $product->set_attributes( [ $attr ] );
        $pid = $product->save();

        $queue = new Description_Queue();
        $count = $queue->schedule_batch( [ $pid ], false );
        $this->assertSame( 1, $count );
        $this->assertCount( 1, Moshia_Test_State::$scheduled_actions );
        $this->assertSame( Description_Queue::AS_HOOK, Moshia_Test_State::$scheduled_actions[0]['hook'] );

        // Run the Action Scheduler worker callback with a stubbed Claude response containing uncertain_fields + attributes.
        Moshia_Test_State::$http_responses[] = [
            'response' => [ 'code' => 200 ],
            'body'     => (string) json_encode( [
                'content' => [
                    [ 'text' => $this->sampleSuccessJson( false, [ 'Exact herbal blend ingredients', 'Brewing temperature' ] ) ],
                ],
            ] ),
        ];

        $queue->process_scheduled_action( $pid, false );

        $this->assertSame( 'done', get_post_meta( $pid, '_mosh_ai_status', true ) );
        $this->assertSame( 'no', get_post_meta( $pid, '_mosh_ai_known', true ) );
        $this->assertSame( 'Samsung', get_post_meta( $pid, '_mosh_brand', true ) );
        $this->assertSame( 'Shop the Samsung 55-inch QLED TV with vivid picture quality.', get_post_meta( $pid, '_yoast_wpseo_metadesc', true ) );

        // B24: uncertain_fields saved AND AI attributes merged alongside Variant.
        $uncertain = get_post_meta( $pid, '_mosh_ai_uncertain', true );
        $this->assertCount( 2, $uncertain );
        $attr_names = array_map( static fn( $a ) => $a->get_name(), wc_get_product( $pid )->get_attributes() );
        $this->assertContains( 'variant', $attr_names );
        $this->assertContains( 'Display', $attr_names );
        $this->assertContains( 'Resolution', $attr_names );

        // Calling without force skips already-done product (no HTTP call made).
        $requests_before = count( Moshia_Test_State::$http_requests );
        $skip_res        = $queue->generate_one( $pid, [ 'name' => 'Local Herbal Tea', 'variant' => '250g', 'price' => '3500' ], Prompt_Builder::context_from_options(), false );
        $this->assertSame( 'done', $skip_res['status'] );
        $this->assertSame( $requests_before, count( Moshia_Test_State::$http_requests ) );

        // B21: force=true genuinely regenerates the completed product!
        Moshia_Test_State::$http_responses[] = [
            'response' => [ 'code' => 200 ],
            'body'     => (string) json_encode( [
                'content' => [
                    [ 'text' => $this->sampleSuccessJson( true, [] ) ],
                ],
            ] ),
        ];
        $regen_res = $queue->generate_one( $pid, [ 'name' => 'Local Herbal Tea', 'variant' => '250g', 'price' => '3500' ], Prompt_Builder::context_from_options(), true );
        $this->assertSame( 'done', $regen_res['status'] );
        $this->assertSame( $requests_before + 1, count( Moshia_Test_State::$http_requests ) );
        $this->assertSame( 'yes', get_post_meta( $pid, '_mosh_ai_known', true ) );
        $this->assertSame( '', get_post_meta( $pid, '_mosh_ai_uncertain', true ) );
    }

    public function testB27DailyQuotaCancelsRemainingActionSchedulerJobs(): void {
        update_option( 'mosh_ai_provider', 'gemini' );
        update_option( 'mosh_gemini_api_key', 'AIza-live' );

        $ids = [];
        for ( $i = 1; $i <= 3; $i++ ) {
            $p = new WC_Product_Simple();
            $p->set_name( "Item {$i}" );
            $p->set_regular_price( '1000.00' );
            $p->set_sku( "PAI-000{$i}" );
            $ids[] = $p->save();
        }

        $queue = new Description_Queue();
        $queue->schedule_batch( $ids, false );
        $this->assertCount( 3, Moshia_Test_State::$scheduled_actions );

        Moshia_Test_State::$http_responses[] = [
            'response' => [ 'code' => 429 ],
            'body'     => (string) json_encode( [
                'error' => [ 'status' => 'RESOURCE_EXHAUSTED', 'message' => 'Daily limit per_day reached' ],
            ] ),
        ];

        $queue->process_scheduled_action( $ids[0], false );

        $this->assertSame( 'failed', get_post_meta( $ids[0], '_mosh_ai_status', true ) );
        $this->assertSame( 'quota_daily', get_post_meta( $ids[0], '_mosh_ai_error_code', true ) );
        $this->assertCount( 0, Moshia_Test_State::$scheduled_actions, 'Remaining AS jobs must be unscheduled on daily quota' );
    }

    public function testV111FallbackFinishUnschedulesASAndPreventsForceDoubleBilling(): void {
        update_option( 'mosh_ai_provider', 'gemini' );
        update_option( 'mosh_gemini_api_key', 'AIza-live' );

        $p = new WC_Product_Simple();
        $p->set_name( 'Samsung Galaxy S25 Ultra' );
        $p->set_regular_price( '1800000.00' );
        $p->set_sku( 'PAI-0001' );
        $pid = $p->save();

        $queue = new Description_Queue();
        $queue->schedule_batch( [ $pid ], true );
        $this->assertCount( 1, Moshia_Test_State::$scheduled_actions );

        // Browser fallback runs generate_one() with force=true first.
        Moshia_Test_State::$http_responses[] = [
            'response' => [ 'code' => 200 ],
            'body'     => (string) json_encode( [
                'candidates' => [
                    [ 'content' => [ 'parts' => [ [ 'text' => $this->sampleSuccessJson() ] ] ] ],
                ],
            ] ),
        ];

        $res = $queue->generate_one( $pid, Description_Queue::build_item_from_product( $p ), Prompt_Builder::context_from_options(), true );
        $this->assertSame( 'done', $res['status'] );

        // 1) Leftover AS job must be unscheduled immediately.
        $this->assertCount( 0, Moshia_Test_State::$scheduled_actions );

        // 2) Native WooCommerce product_brand taxonomy must be populated alongside _mosh_brand.
        $this->assertSame( 'Samsung', get_post_meta( $pid, '_mosh_brand', true ) );
        $this->assertSame( [ 'Samsung' ], Moshia_Test_State::$object_terms[ $pid ]['product_brand'] ?? [] );

        // 3) Even if a stale force=true Action Scheduler callback fires later, 0 extra HTTP requests occur.
        $requests_before = count( Moshia_Test_State::$http_requests );
        $queue->process_scheduled_action( $pid, true );
        $this->assertSame( $requests_before, count( Moshia_Test_State::$http_requests ) );
    }

    public function testV111ZeroTokenTestApiConnectionSuccessAndErrors(): void {
        $settings = new Settings();

        // 1) Success with newly pasted Gemini key (GET /v1beta/models/gemini-3.5-flash-lite).
        Moshia_Test_State::$http_responses[] = [
            'response' => [ 'code' => 200 ],
            'body'     => '{"name":"models/gemini-3.5-flash-lite"}',
        ];
        $_POST = [
            'provider' => 'gemini',
            'model'    => 'gemini-3.5-flash-lite',
            'api_key'  => 'AIza-brand-new',
        ];
        try {
            $settings->handle_test_connection();
        } catch ( Moshia_Json_Exception $e ) {
            $this->assertTrue( $e->payload['success'] );
            $this->assertStringContainsString( 'gemini-3.5-flash-lite', $e->payload['data']['message'] );
        }
        $this->assertSame( 'GET', Moshia_Test_State::$http_requests[0]['method'] );

        // 2) Masked dots fall back to saved OpenAI key and return clear 404 model_not_found error.
        update_option( 'mosh_openai_api_key', 'sk-saved' );
        Moshia_Test_State::$http_responses[] = [
            'response' => [ 'code' => 404 ],
            'body'     => '{"error":{"code":"model_not_found","message":"The model does not exist"}}',
        ];
        $_POST = [
            'provider'     => 'openai',
            'model'        => '__custom__',
            'custom_model' => 'gpt-nonexistent',
            'api_key'      => '•••••••••••••••••••••••',
        ];
        try {
            $settings->handle_test_connection();
        } catch ( Moshia_Json_Exception $e ) {
            $this->assertFalse( $e->payload['success'] );
            $this->assertSame( 'model_not_found', $e->payload['data']['error_code'] );
        }
        $this->assertSame( 'Bearer sk-saved', Moshia_Test_State::$http_requests[1]['args']['headers']['Authorization'] );
    }
}
