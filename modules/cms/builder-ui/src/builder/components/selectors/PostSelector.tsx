import React, { useEffect, useState } from 'react';
import { normalizeSelectedIds } from '../../core/properties/widgetSource';

export interface PostSelectorProps {
  value: number[];
  onChange: (value: number[]) => void;
  contentType?: string;
}

export const PostSelector: React.FC<PostSelectorProps> = ({ value, onChange, contentType = 'post' }) => {
  const [posts, setPosts] = useState<Array<{ id: number; title: string; slug?: string }>>([]);
  const [loading, setLoading] = useState(true);
  const [search, setSearch] = useState('');

  useEffect(() => {
    let cancelled = false;
    const fetchPosts = async () => {
      try {
        const params = new URLSearchParams({
          type: contentType,
          limit: '50',
          source_mode: 'latest',
          order_by: 'title',
          order: 'asc',
        });
        const response = await fetch(`/api/v1/cms/builder/widget-data/posts?${params.toString()}`, {
          credentials: 'include',
          headers: { 'Accept': 'application/json' },
        });
        const data = await response.json();
        if (!cancelled) {
          setPosts(Array.isArray(data?.data) ? data.data : []);
        }
      } catch (error) {
        console.error('Failed to fetch selectable content:', error);
        if (!cancelled) {
          setPosts([]);
        }
      } finally {
        if (!cancelled) {
          setLoading(false);
        }
      }
    };

    setLoading(true);
    fetchPosts();
    return () => { cancelled = true; };
  }, [contentType]);

  const normalizedValue = normalizeSelectedIds(value);
  const searchNeedle = search.trim().toLowerCase();
  const filteredPosts = posts.filter((post) => {
    if (searchNeedle === '') {
      return true;
    }
    return String(post.title || '').toLowerCase().includes(searchNeedle)
      || String(post.slug || '').toLowerCase().includes(searchNeedle);
  });

  const handleToggle = (postId: number) => {
    if (normalizedValue.includes(postId)) {
      onChange(normalizedValue.filter((id) => id !== postId));
    } else {
      onChange([...normalizedValue, postId]);
    }
  };

  if (loading) {
    return <div className="text-xs text-white/60">Loading {contentType === 'page' ? 'pages' : 'posts'}...</div>;
  }

  if (posts.length === 0) {
    return <div className="text-xs text-white/60">No published {contentType === 'page' ? 'pages' : 'posts'} found.</div>;
  }

  return (
    <div className="space-y-2">
      <input
        type="text"
        value={search}
        onChange={(e) => setSearch(e.target.value)}
        placeholder={`Search ${contentType === 'page' ? 'pages' : 'posts'}...`}
        className="w-full px-2 py-1.5 text-xs bg-[#1e1e1e] border border-[#3c3c3c] text-white/90 placeholder-white/30 focus:outline-none focus:border-[#0078d4]"
      />
      <div className="text-[10px] text-white/50">
        {normalizedValue.length} selected
      </div>
      <div className="space-y-2 max-h-40 overflow-y-auto">
        {filteredPosts.map((post) => (
          <label key={post.id} className="flex items-start gap-2 text-xs text-white/80 cursor-pointer hover:text-white">
            <input
              type="checkbox"
              checked={normalizedValue.includes(post.id)}
              onChange={() => handleToggle(post.id)}
              className="w-3 h-3 mt-0.5 bg-[#1e1e1e] border border-[#3c3c3c] rounded focus:outline-none focus:border-[#0078d4]"
            />
            <span className="leading-5">{post.title || `Untitled #${post.id}`}</span>
          </label>
        ))}
      </div>
    </div>
  );
};
