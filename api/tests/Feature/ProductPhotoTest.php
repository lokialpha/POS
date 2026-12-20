<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('tenant')]
class ProductPhotoTest extends PostgresTestCase
{
    public function test_product_images_are_scoped_and_preserved_when_stock_changes(): void
    {
        $manager = $this->seedMember('photo-manager@example.test', 'correct-horse', true);
        $other = $this->seedMember('photo-other@example.test', 'correct-horse', true);
        $role = $this->migrator()->table('roles')->where('id', $manager['role_id']);
        $role->update(['key' => 'manager']);
        $this->withSessionCookie($this->loginRequest('photo-manager@example.test','correct-horse')->assertOk());
        $branch = $manager['branch_id'];
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aZ1kAAAAASUVORK5CYII=';
        $fields = ['branch'=>$branch,'name'=>'Tea','category'=>'Drinks','price'=>100,'stock'=>5,'barcode'=>'TEA'];
        $this->postJson('/api/v1/products', $fields+['photo'=>'data:image/jpeg;base64,YQ=='])->assertUnprocessable();
        $this->postJson('/api/v1/products', $fields+['photo'=>$png])->assertOk();
        $list = '/api/v1/register?branch='.$branch;
        $row = $this->getJson($list)->assertJsonMissingPath('products.0.photo')->json('products.0');
        $photo = '/api/v1/products/photo?branch='.$branch.'&id='.$row['id'].'&version='.$row['photo_version'];
        $this->get($photo)->assertOk()->assertHeader('Content-Type','image/png');
        $this->get(str_replace($branch,$other['branch_id'],$photo))->assertForbidden();
        $edit = $fields+['id'=>$row['id'],'revision'=>1];
        $role->update(['key'=>'warehouse']);
        $this->postJson('/api/v1/products', $edit+['photo'=>null])->assertForbidden();
        $this->postJson('/api/v1/products', ['stock'=>8]+$edit)->assertOk();
        $role->update(['key'=>'cashier']);
        $this->get($photo)->assertOk();
        $role->update(['key'=>'manager']);
        $this->getJson($list)->assertJsonPath('products.0.photo_version',$row['photo_version']);
        $this->postJson('/api/v1/products', ['revision'=>2,'photo'=>null]+$edit)->assertOk();
        $this->get($photo)->assertNotFound();
    }
}
