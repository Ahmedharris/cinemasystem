import { Link } from 'react-router-dom';
import { Bell, Play, Star } from 'lucide-react';
import Poster from './Poster';
import { q } from '../lib/db';
import { dateMed, fmtDuration } from '../lib/format';

export default function MovieCard({ movie, onTrailer, onRemind }) {
  const rating = q.ratingOf(movie.movie_id);
  const soon = movie.movie_status === 'COMING_SOON';
  const url = `/movie/${movie.movie_id}`;
  return (
    <article className="movie-card min-w-0">
      <div className="relative">
        <Link to={url} className="block" aria-label={`View ${movie.title}`}>
          <Poster movie={movie} />
        </Link>
        {onTrailer && (
          <button className="poster-preview" onClick={() => onTrailer(movie)} aria-label={`Trailer for ${movie.title}`}>
            <Play size={14} fill="currentColor" />
          </button>
        )}
      </div>
      <div className="flex gap-2 items-start justify-between mt-3">
        <Link to={url} className="text-sm sm:text-base font-semibold leading-snug hover:text-gold">{movie.title}</Link>
        {rating.count > 0 && <span className="flex items-center gap-1 text-xs font-medium pt-1"><Star size={12} className="text-gold fill-gold" />{rating.avg.toFixed(1)}</span>}
      </div>
      <div className="text-xs text-fg2 mt-1.5">
        {soon ? `Opens ${dateMed(movie.release_date)}` : `${movie.content_rating} · ${fmtDuration(movie.duration_minutes)} · ${movie.language}`}
      </div>
      {soon && onRemind && (
        <button className="mt-3 flex items-center gap-1.5 text-gold text-xs font-medium" onClick={() => onRemind(movie)}><Bell size={14} /> Remind me</button>
      )}
    </article>
  );
}
