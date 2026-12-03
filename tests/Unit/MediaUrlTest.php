<?php

namespace Tests\Unit;

use App\Helpers\MediaUrl;
use Tests\TestCase;

/** One rule for public media addresses: same relative path, current environment's host. */
class MediaUrlTest extends TestCase
{
    public function test_every_saved_shape_points_at_this_servers_storage(): void
    {
        $base = url('storage');
        $cases = [
            'http://localhost:8000/storage/uploads/701/cvphoto/u/1.jpg' => 'uploads/701/cvphoto/u/1.jpg',
            'http://192.168.1.68:8000/storage/uploads/701/coverphoto/u/2.jpg' => 'uploads/701/coverphoto/u/2.jpg',
            'https://api.nexsuz.com/storage/uploads/701/JobPosting/u/3.jpg' => 'uploads/701/JobPosting/u/3.jpg',
            '/storage/uploads/723/JobPosting/u/4.png' => 'uploads/723/JobPosting/u/4.png',
            '/storage/app/public/uploads/posts/701/u/5.jpg' => 'uploads/posts/701/u/5.jpg',
            'uploads/business/logo/u/logo.png' => 'uploads/business/logo/u/logo.png',
            'http://localhost/storage/uploads/12/cover_photo/u/6.jpg' => 'uploads/12/cover_photo/u/6.jpg',
        ];
        foreach ($cases as $saved => $relative) {
            $this->assertSame("{$base}/{$relative}", MediaUrl::normalize($saved), $saved);
        }
    }

    public function test_old_default_avatar_references_use_the_avatar_shipped_with_the_code(): void
    {
        foreach (['https://exploredition.com/storage/app/public/uploads/DEFAULTPROFILE/DEFAULTPROFILE.png',
            'https://api.nexsuz.com/storage/uploads/DEFAULTPROFILE/DEFAULTPROFILE.png',
            '/storage/uploads/DEFAULTPROFILE/DEFAULTPROFILE.png'] as $old) {
            $this->assertSame(url('images/default-profile.png'), MediaUrl::normalize($old), $old);
        }
    }

    public function test_private_files_and_other_values_are_never_turned_into_public_links(): void
    {
        foreach ([
            'uploads/721/resumes/abc.pdf',
            'uploads/9999/AppliedJobsResume/x.pdf',
            'contact-inquiries/1/file.pdf',
            'https://lh3.googleusercontent.com/a/photo.jpg',
            'default.jpg',
            null,
        ] as $value) {
            $this->assertSame($value, MediaUrl::normalize($value));
        }
    }
}
