<?php

namespace Tests\Feature;

use App\Models\{Player, User};
use App\Services\PlayerWorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PlayerPlusAjaxSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_same_route_fragment_preserves_linked_default_sponsor_search_pagination_and_privacy(): void
    {
        $actor=User::factory()->create();
        $linked=Player::factory()->create(['userId'=>$actor->id,'name'=>'Linked','surname'=>'Household']);
        Player::factory()->count(21)->create(['name'=>'Anje','surname'=>'Fictional','email'=>'PRIVATE_CONTACT@example.test']);
        $this->mock(PlayerWorkspaceContext::class)->shouldReceive('fromRequest')->andReturn(['player'=>$linked,
            'players'=>collect([$linked]),'related'=>false,'canViewRating'=>false,'snapshot'=>null]);
        $this->actingAs($actor);
        $url=route('player-plus.index',['player'=>$linked->id]);
        $page=$this->get($url)->assertOk()->assertSee('data-plus-player-search', false)->assertSee('Linked Household')->assertDontSee('Anje Fictional');
        $headers=['X-Player-Plus-Search'=>'1','Accept'=>'application/json'];
        $default=$this->getJson($url,$headers)->assertOk()->assertJsonPath('total',1);
        $this->assertStringContainsString('Linked Household',$default->json('html'));
        $found=$this->getJson($url.'&search=anje',$headers)->assertOk()->assertJsonPath('total',21);
        $this->assertSame(20,substr_count($found->json('html'),'list-group-item-action'));
        $this->assertStringContainsString('search=anje',$found->json('html'));
        $this->assertStringContainsString('player='.$linked->id,$found->json('html'));
        $this->assertStringNotContainsString('PRIVATE_CONTACT',$found->getContent());
        $this->assertStringNotContainsString('<html',$found->json('html'));
        $this->assertStringContainsString('no-store',$found->headers->get('Cache-Control'));
        $second=$this->getJson($url.'&search=anje&page=2',$headers)->assertOk();
        $this->assertSame(1,substr_count($second->json('html'),'list-group-item-action'));
        $this->getJson($url.'&search=absent',$headers)->assertOk()->assertJsonPath('total',0);
        $this->getJson($url.'&search=an',$headers)->assertUnprocessable()->assertJsonValidationErrors('search');
        $this->assertDatabaseCount('player_plus_orders',0);
        $this->assertDatabaseCount('wallet_transactions',0);
        if (getenv('CT_PLUS_SEARCH_QA_HTML')==='1') {
            $dir=storage_path('framework/testing/plus-search'); File::ensureDirectoryExists($dir);
            File::put($dir.'/page.html',$page->getContent()); File::put($dir.'/linked.json',$default->getContent());
            File::put($dir.'/found.json',$found->getContent()); File::put($dir.'/second.json',$second->getContent());
        }
    }

    public function test_fragment_does_not_admit_guests(): void
    {
        $this->getJson(route('player-plus.index'),['X-Player-Plus-Search'=>'1'])->assertUnauthorized();
    }
}
