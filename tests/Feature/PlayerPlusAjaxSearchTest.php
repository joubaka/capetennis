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
        $pickerHeaders=['X-Player-Plus-Picker'=>'1','Accept'=>'application/json'];
        $picker=$this->getJson($url.'&search=anje',$pickerHeaders)->assertOk()->assertJsonCount(20,'results')->assertJsonPath('pagination.more',true);
        $pickerSecond=$this->getJson($url.'&search=anje&page=2',$pickerHeaders)->assertOk()->assertJsonCount(1,'results')->assertJsonPath('pagination.more',false);
        $this->assertSame(['id','text','url'],array_keys($picker->json('results.0')));
        $this->assertSame(route('player-plus.player',$picker->json('results.0.id')),$picker->json('results.0.url'));
        $this->assertStringNotContainsString('PRIVATE_CONTACT',$picker->getContent());
        $this->assertStringContainsString('no-store',$picker->headers->get('Cache-Control'));
        $this->getJson($url.'&search=%20%20%20',$pickerHeaders)->assertUnprocessable()->assertJsonValidationErrors('search');
        $this->getJson($url.'&search=%20an%20',$pickerHeaders)->assertUnprocessable();
        $this->getJson($url.'&search=%20anje%20',$pickerHeaders)->assertOk()->assertJsonCount(20,'results');
        $escapedPlayer=Player::factory()->create(['name'=>'Special <script>window.BAD_NAME=1</script>','surname'=>'& Example','dateOfBirth'=>'2012-04-05',
            'email'=>'PRIVATE_PICKER_CONTACT@example.test','cellNr'=>'PRIVATE_PICKER_PHONE']);
        $escaped=$this->getJson($url.'&search=Special',$pickerHeaders)->assertOk()->assertJsonCount(1,'results');
        $this->assertStringContainsString('<script>window.BAD_NAME=1</script>',$escaped->json('results.0.text'));
        $this->assertStringContainsString('& Example',$escaped->json('results.0.text'));
        $this->assertStringContainsString('Born 2012',$escaped->json('results.0.text'));
        foreach(['PRIVATE_PICKER_CONTACT','PRIVATE_PICKER_PHONE','2012-04-05'] as $private) $this->assertStringNotContainsString($private,$escaped->getContent());
        $this->assertDatabaseCount('player_plus_orders',0);
        $this->assertDatabaseCount('wallet_transactions',0);
        if (getenv('CT_PLUS_SEARCH_QA_HTML')==='1') {
            $dir=storage_path('framework/testing/plus-search'); File::ensureDirectoryExists($dir);
            File::put($dir.'/page.html',$page->getContent()); File::put($dir.'/linked.json',$default->getContent());
            File::put($dir.'/found.json',$found->getContent()); File::put($dir.'/second.json',$second->getContent());
            File::put($dir.'/picker.json',$picker->getContent()); File::put($dir.'/picker-second.json',$pickerSecond->getContent());
            File::put($dir.'/picker-escaped.json',$escaped->getContent());
        }
    }

    public function test_fragment_does_not_admit_guests(): void
    {
        $this->getJson(route('player-plus.index'),['X-Player-Plus-Search'=>'1'])->assertUnauthorized();
        $this->getJson(route('player-plus.index',['search'=>'Anje']),['X-Player-Plus-Picker'=>'1'])->assertUnauthorized();
    }
}
