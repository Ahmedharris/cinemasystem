import { useState } from 'react';

const photos = import.meta.glob('../assets/films/*.webp', { eager: true, import: 'default' });

// Match by title, not database ID: an imported catalogue can use different IDs.
const artwork = {
  'midnight pursuit': 'pursuit',
  'laugh riot': 'riot',
  'orbit zero': 'orbit',
  'the quiet house': 'quiet',
  'monsoon letters': 'monsoon',
  'pixel pals': 'pixel',
  'iron dynasty': 'dynasty',
  'last train home': 'train',
  'neon heist': 'heist',
  'avengers: doomsday': 'doomsday',
  'dune: part three': 'dune',
  'violent night 2': 'night',
  hexed: 'hexed',
  sanjog: 'sanjog',
  'victorian psycho': 'psycho',
  'godzilla minus zero': 'godzilla',
  'the hunger games: sunrise on the reaping': 'reaping'
};

function useArtwork(movie) {
  const [failedUrl, setFailedUrl] = useState(null);
  const key = artwork[movie.title.trim().toLowerCase()] || 'cinema';
  const supplied = movie.poster_url && movie.poster_url !== failedUrl;
  return {
    key, supplied,
    src: supplied ? movie.poster_url : photos[`../assets/films/${key}.webp`],
    onError: supplied ? () => setFailedUrl(movie.poster_url) : undefined
  };
}

export function Backdrop({ movie, className = '' }) {
  const art = useArtwork(movie);
  return (
    <div className={`film-backdrop ${className}`} data-film={art.key}>
      <img src={art.src} alt="" onError={art.onError} className="w-full h-full object-cover" />
    </div>
  );
}

export default function Poster({ movie, showTitle = true, className = '', children }) {
  const art = useArtwork(movie);
  return (
    <div className={`poster ${className}`} data-film={art.supplied ? 'custom' : art.key}>
      <img src={art.src} alt="" onError={art.onError} loading="lazy" />
      {showTitle && !art.supplied && <span className="poster-title" aria-hidden="true">{movie.title}</span>}
      {children}
    </div>
  );
}
