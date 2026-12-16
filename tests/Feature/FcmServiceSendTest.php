<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Services\FcmService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FcmServiceSendTest extends TestCase
{
    private string $credentials;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('full_name')->nullable();
            $table->string('fcm_token')->nullable();
            $table->timestamps();
        });

        $this->credentials = 'storage/framework/testing-fcm-credentials.json';
        @mkdir(dirname(base_path($this->credentials)), 0777, true);
        file_put_contents(base_path($this->credentials), json_encode(['project_id' => 'absensi-uji']));
        $_ENV['FIREBASE_CREDENTIALS'] = $_SERVER['FIREBASE_CREDENTIALS'] = $this->credentials;
        putenv('FIREBASE_CREDENTIALS='.$this->credentials);
        Cache::put('fcm_access_token', 'token-akses', 3500);
    }

    protected function tearDown(): void
    {
        @unlink(base_path($this->credentials));
        unset($_ENV['FIREBASE_CREDENTIALS'], $_SERVER['FIREBASE_CREDENTIALS']);
        putenv('FIREBASE_CREDENTIALS');
        parent::tearDown();
    }

    private function employee(string $token): Employee
    {
        return Employee::forceCreate(['full_name' => 'Uji', 'fcm_token' => $token]);
    }

    public function test_a_push_without_data_sends_no_data_field(): void
    {
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'projects/x/messages/1'])]);

        $this->assertTrue(FcmService::sendToEmployee($this->employee('hp-a'), 'Pengajuan Disetujui', 'Cuti disetujui'));

        Http::assertSent(function (Request $request) {
            $message = $request->data()['message'];

            return str_contains($request->url(), 'projects/absensi-uji/messages:send')
                && $message['token'] === 'hp-a'
                && ! array_key_exists('data', $message)
                && ! str_contains($request->body(), '"data":[]');
        });
    }

    public function test_data_values_are_sent_as_text(): void
    {
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'projects/x/messages/1'])]);

        FcmService::sendToEmployee($this->employee('hp-a'), 'Judul', 'Isi', ['type' => 'leave', 'id' => 7]);

        Http::assertSent(fn (Request $request) => $request->data()['message']['data'] === ['type' => 'leave', 'id' => '7']);
    }

    public function test_an_unregistered_token_is_cleared_from_every_employee_using_it(): void
    {
        Http::fake(['fcm.googleapis.com/*' => Http::response([
            'error' => [
                'code' => 404,
                'message' => 'NotRegistered',
                'status' => 'NOT_FOUND',
                'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']],
            ],
        ], 404)]);

        $nofi = $this->employee('hp-bersama');
        $avissa = $this->employee('hp-bersama');
        $other = $this->employee('hp-lain');

        $this->assertFalse(FcmService::sendToEmployee($nofi, 'Judul', 'Isi'));

        $this->assertNull($nofi->fresh()->fcm_token);
        $this->assertNull($avissa->fresh()->fcm_token);
        $this->assertSame('hp-lain', $other->fresh()->fcm_token);
    }

    public function test_other_failures_keep_the_token(): void
    {
        Http::fake(['fcm.googleapis.com/*' => Http::response([
            'error' => ['code' => 404, 'message' => 'Not found', 'status' => 'NOT_FOUND'],
        ], 404)]);

        $employee = $this->employee('hp-a');

        $this->assertFalse(FcmService::sendToEmployee($employee, 'Judul', 'Isi'));
        $this->assertSame('hp-a', $employee->fresh()->fcm_token);
    }
}
