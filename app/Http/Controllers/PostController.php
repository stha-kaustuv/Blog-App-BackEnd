<?php

namespace App\Http\Controllers;

use App\Models\Post;
use Illuminate\Http\Request;
use App\Exports\PostsExport;
use Illuminate\Support\Facades\Auth;
use Maatwebsite\Excel\Facades\Excel;
use Plank\Mediable\MediaUploader;

class PostController extends Controller
{
    public function index(Request $request)
    {
        $query = Post::with(['category','author']);

        // Search functionality
        if ($request->has('search') && !empty($request->search)) {
            $searchTerm = $request->search;

            $query->where(function($q) use ($searchTerm) {
                $q->where('title', 'like', '%' . $searchTerm . '%')
                    ->orWhere('body', 'like', '%' . $searchTerm . '%')
                    ->orWhereHas('author', function($authorQuery) use ($searchTerm) {
                        $authorQuery->where('name', 'like', '%' . $searchTerm . '%');
                    })
                    ->orWhereHas('category', function($categoryQuery) use ($searchTerm) {
                        $categoryQuery->where('name', 'like', '%' . $searchTerm . '%');
                    });
            });
        }

        // Filter by category
        if ($request->has('category_id') && !empty($request->category_id)) {
            $query->where('category_id', $request->category_id);
        }

        // Filter by author
        if ($request->has('author_id') && !empty($request->author_id)) {
            $query->where('author_id', $request->author_id);
        }

        // Date range filter
        if ($request->has('date_from') && !empty($request->date_from)) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }

        if ($request->has('date_to') && !empty($request->date_to)) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        // Sorting
        $sortBy = $request->get('sort_by', 'created_at');
        $sortDirection = $request->get('sort_direction', 'desc');

        // Validate sort fields to prevent SQL injection
        $allowedSortFields = ['id', 'title', 'created_at', 'updated_at'];
        if (in_array($sortBy, $allowedSortFields)) {
            $query->orderBy($sortBy, $sortDirection);
        } else {
            $query->orderBy('created_at', 'desc');
        }

        // Pagination
        $perPage = $request->get('per_page', 15);
        $perPage = min($perPage, 100); // Limit to max 100 items per page

        if ($request->has('paginate') && $request->paginate === 'true') {
            $posts = $query->paginate($perPage);

            $formatted = $posts->getCollection()->map(function($post) {
                return $this->formatPost($post);
            });

            $posts->setCollection($formatted);
            return response()->json($posts);
        } else {
            $posts = $query->get();
            $formatted = $posts->map(function($post) {
                return $this->formatPost($post);
            });

            return response()->json($formatted);
        }
    }

    /**
     * Advanced search endpoint
     */
    public function search(Request $request)
    {
        $request->validate([
            'query' => 'required|string|min:1|max:255',
            'filters' => 'nullable|array',
            'filters.category_id' => 'nullable|integer|exists:categories,id',
            'filters.author_id' => 'nullable|integer|exists:users,id',
            'filters.date_from' => 'nullable|date',
            'filters.date_to' => 'nullable|date|after_or_equal:filters.date_from',
        ]);

        $searchQuery = $request->query;
        $filters = $request->get('filters', []);

        $query = Post::with(['category','author']);

        // Main search across multiple fields
        $query->where(function($q) use ($searchQuery) {
            $q->where('title', 'like', '%' . $searchQuery . '%')
                ->orWhere('body', 'like', '%' . $searchQuery . '%')
                ->orWhereHas('author', function($authorQuery) use ($searchQuery) {
                    $authorQuery->where('name', 'like', '%' . $searchQuery . '%');
                })
                ->orWhereHas('category', function($categoryQuery) use ($searchQuery) {
                    $categoryQuery->where('name', 'like', '%' . $searchQuery . '%');
                });
        });

        // Apply filters
        if (isset($filters['category_id'])) {
            $query->where('category_id', $filters['category_id']);
        }

        if (isset($filters['author_id'])) {
            $query->where('author_id', $filters['author_id']);
        }

        if (isset($filters['date_from'])) {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }

        if (isset($filters['date_to'])) {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }

        // Relevance sorting (basic implementation)
        $query->orderByRaw("
            CASE
                WHEN title LIKE ? THEN 1
                WHEN body LIKE ? THEN 2
                ELSE 3
            END
        ", ['%' . $searchQuery . '%', '%' . $searchQuery . '%'])
            ->orderBy('created_at', 'desc');

        $posts = $query->paginate(15);

        $formatted = $posts->getCollection()->map(function($post) {
            return $this->formatPost($post);
        });

        $posts->setCollection($formatted);

        return response()->json([
            'data' => $posts,
            'search_query' => $searchQuery,
            'total_results' => $posts->total(),
        ]);
    }

    /**
     * Get search suggestions/autocomplete
     */
    public function suggestions(Request $request)
    {
        $request->validate([
            'query' => 'required|string|min:1|max:100',
            'limit' => 'nullable|integer|min:1|max:20',
        ]);

        $searchQuery = $request->query;
        $limit = $request->get('limit', 10);

        // Get title suggestions
        $titleSuggestions = Post::where('title', 'like', '%' . $searchQuery . '%')
            ->select('title')
            ->distinct()
            ->limit($limit)
            ->pluck('title');

        // Get author suggestions
        $authorSuggestions = Post::whereHas('author', function($q) use ($searchQuery) {
            $q->where('name', 'like', '%' . $searchQuery . '%');
        })
            ->with('author:id,name')
            ->select('author_id')
            ->distinct()
            ->limit($limit)
            ->get()
            ->pluck('author.name')
            ->filter();

        // Get category suggestions
        $categorySuggestions = Post::whereHas('category', function($q) use ($searchQuery) {
            $q->where('name', 'like', '%' . $searchQuery . '%');
        })
            ->with('category:id,name')
            ->select('category_id')
            ->distinct()
            ->limit($limit)
            ->get()
            ->pluck('category.name')
            ->filter();

        return response()->json([
            'suggestions' => [
                'titles' => $titleSuggestions,
                'authors' => $authorSuggestions,
                'categories' => $categorySuggestions,
            ]
        ]);
    }

    /**
     * Format post data for API response
     */
    private function formatPost($post)
    {
        return [
            'id' => $post->id,
            'title' => $post->title,
            'author_name' => $post->author?->name,
            'author_id' => $post->author?->id,
            'body' => $post->body,
            'category_name' => $post->category?->name,
            'image' => $post->firstMedia('featured')?->getUrl(), // ✅ Plank way
            'category_id' => $post->category_id,
            'created_at' => $post->created_at,
            'updated_at' => $post->updated_at,
        ];
    }



    public function store(Request $request, MediaUploader $uploader)
    {
        $validated = $request->validate([
            'title' => 'required',
            'body' => 'required',
            'image' => 'nullable|file|image|max:2048',
            'category_id' => 'required|integer|exists:categories,id',
        ]);

        $validated['author_id'] = Auth::user()->id;
//        dd($validated);

        $post = Post::create($validated);

        if ($request->hasFile('image')) {
            $media = $uploader->fromSource($request->file('image'))
                ->toDisk('public')
                ->toDirectory('posts')
                ->upload();

            $post->attachMedia($media, 'featured');
        }
        return response()->json([
            'message' => 'Post created successfully',
            'post' => $post->load(['category','author'])
        ], 201);
    }


    public function update(Request $request, Post $post, MediaUploader $uploader)
    {
        $validated = $request->validate([
            'title' => 'required',
            'body' => 'required',
            'category_id' => 'required|exists:categories,id',
            'image' => 'nullable|file|image|max:2048',
        ]);

        if ($post->author_id != auth()->id()) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $post->update($validated);

        // If new image is uploaded
        if ($request->hasFile('image')) {
            // Optional: remove old image
            $post->detachMediaTags('featured');

            $media = $uploader->fromSource($request->file('image'))
                ->toDisk('public')
                ->toDirectory('posts')
                ->upload();

            $post->attachMedia($media, 'featured');
        }

        return response()->json([
            'message' => 'Post updated successfully',
            'post' => $this->formatPost($post->load(['category','author']))
        ]);
    }


    public function show(Post $post)
    {
        $post->load(['category','author']);
        return response()->json($this->formatPost($post));
    }

    public function destroy(Post $post)
    {
        if($post->author_id != auth()->id()){
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $post->delete();

        return response()->json([
            'message' => 'Post deleted successfully',
        ]);
    }

    public function export(Request $request)
    {
        // You can also apply search filters to export
        return Excel::download(new PostsExport($request->all()), 'posts.xlsx');
    }
}
