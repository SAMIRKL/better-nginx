<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Website>
 */
class WebsiteFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->domainWord();
        return [
            'name' => ucfirst($name),
            'slug' => $name,
            'type' => 'static',
            'source' => 'managed',
            'status' => 'pending',
            'template' => 'static',
            'template_version' => 1,
            'document_root' => '/var/www/' . $name . '/public',
            'settings' => [],
        ];
    }
}
