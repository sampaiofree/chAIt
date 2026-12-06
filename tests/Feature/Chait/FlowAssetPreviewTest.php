<?php

use App\Models\FlowAsset;
use App\Models\User;
use App\Models\WorkspaceMembership;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->previewOwner = User::factory()->create();
    $this->previewWorkspace = $this->previewOwner->fresh()->currentWorkspace;
    $this->previewFlow = $this->previewWorkspace->flows()->create(['name' => 'Prévia', 'graph' => ['nodes' => [], 'edges' => []]]);
    $this->previewBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAFAAAAAoAQMAAABTru9CAAAAIGNIUk0AAHomAACAhAAA+gAAAIDoAAB1MAAA6mAAADqYAAAXcJy6UTwAAAAGUExURU9G5f///23FO4cAAAABYktHRAH/Ai3eAAAADklEQVQY02NgGAVDEQAAAbgAAd1SWY8AAAAASUVORK5CYII=');
    Storage::disk('local')->put('flows/preview.png', $this->previewBytes);
    $this->previewAsset = FlowAsset::create([
        'workspace_id' => $this->previewWorkspace->id, 'flow_id' => $this->previewFlow->id,
        'disk' => 'local', 'path' => 'flows/preview.png', 'original_name' => 'imagem.png',
        'mime_type' => 'image/png', 'size' => strlen($this->previewBytes),
    ]);
    $this->previewUrl = route('workspaces.flows.assets.preview', [$this->previewWorkspace, $this->previewFlow, $this->previewAsset]);
});

test('image previews are private and can be revalidated without an edit lock even for active flows', function () {
    $this->previewFlow->update(['is_active' => true]);
    $response = $this->actingAs($this->previewOwner)->get($this->previewUrl)
        ->assertOk()->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Content-Disposition', 'inline')->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertContent($this->previewBytes);
    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-cache');
    $this->withHeader('If-None-Match', $response->headers->get('ETag'))->get($this->previewUrl)->assertStatus(304)->assertContent('');
});

test('image previews require authentication', function () {
    $this->getJson($this->previewUrl)->assertUnauthorized();
});

test('image previews require the flow management permission', function () {
    $member = User::factory()->create();
    WorkspaceMembership::create([
        'workspace_id' => $this->previewWorkspace->id, 'user_id' => $member->id,
        'role' => 'agent', 'joined_at' => now(),
    ]);
    $this->actingAs($member)->get($this->previewUrl)->assertForbidden();
    $this->withHeader('If-None-Match', '"'.hash('sha256', $this->previewBytes).'"')->get($this->previewUrl)->assertForbidden();
});

test('image previews cannot be requested through another flow or workspace', function () {
    $otherFlow = $this->previewWorkspace->flows()->create(['name' => 'Outro', 'graph' => ['nodes' => [], 'edges' => []]]);
    $this->actingAs($this->previewOwner)->get(route('workspaces.flows.assets.preview', [$this->previewWorkspace, $otherFlow, $this->previewAsset]))->assertNotFound();
    $foreignOwner = User::factory()->create();
    $this->actingAs($foreignOwner)->get($this->previewUrl)->assertForbidden();
    $this->previewAsset->update(['workspace_id' => $foreignOwner->fresh()->currentWorkspace->id]);
    $this->actingAs($this->previewOwner)->get($this->previewUrl)->assertNotFound();
});

test('previews reject non-image assets', function (string $mime) {
    $this->previewAsset->update(['mime_type' => $mime]);
    $this->actingAs($this->previewOwner)->get($this->previewUrl)->assertNotFound();
})->with(['video/mp4', 'application/pdf', 'audio/mpeg']);

test('previews reject missing corrupt or unsupported stored images', function (string $case) {
    match ($case) {
        'missing' => Storage::disk('local')->delete($this->previewAsset->path),
        'corrupt' => Storage::disk('local')->put($this->previewAsset->path, 'not an image'),
        'disk' => $this->previewAsset->update(['disk' => 'public']),
        'extension' => $this->previewAsset->update(['original_name' => 'imagem.svg']),
        'unknown' => $this->previewAsset->delete(),
    };
    $this->actingAs($this->previewOwner)->get($this->previewUrl)->assertNotFound();
})->with(['missing', 'corrupt', 'disk', 'extension', 'unknown']);
