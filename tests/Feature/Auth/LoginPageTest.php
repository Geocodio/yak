<?php

it('renders the login video with the walker clip and poster', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertSee('/videos/yak-sunglasses.mp4', false)
        ->assertSee('/videos/yak-sunglasses-poster.jpg', false)
        ->assertSee('data-testid="google-signin"', false)
        ->assertSee('href="https://geocodio.github.io/yak/"', false)
        ->assertDontSee('Team access only');
});
