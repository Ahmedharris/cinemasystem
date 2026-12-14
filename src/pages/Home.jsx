import { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { ArrowRight, CalendarDays, ChevronDown, ChevronLeft, ChevronRight, Clapperboard, Copy, MapPin, Play, Star, Ticket } from 'lucide-react';
import { useDb, useDocumentTitle, useStored } from '../hooks/useDb';
import { availability, isBookable, promoStatus, q } from '../lib/db';
import { dateMed, fmtDuration, money, nextDays, relDay, time12 } from '../lib/format';
import { useUI } from '../context/UIContext';
import { Backdrop } from '../components/Poster';
import MovieCard from '../components/MovieCard';
import TrailerModal from '../components/TrailerModal';
import { EmptyState } from '../components/ui/Misc';

function Spotlight({ movies, onTrailer }) {
  const [slide, setSlide] = useState(0);
  if (!movies.length) return null;
  const index = slide % movies.length;
  const movie = movies[index];
  const rating = q.ratingOf(movie.movie_id);
  const genres = q.genresOf(movie.movie_id).map((g) => g.genre_name);
  const step = (by) => setSlide((index + by + movies.length) % movies.length);
  return (
    <section className="spotlight" aria-label="Featured movies" aria-roledescription="carousel">
      <Backdrop key={movie.movie_id} movie={movie} className="spotlight-art" />
      <div className="container-x spotlight-inner">
        <div className="spotlight-copy" aria-live="polite" aria-atomic="true">
          <div className="eyebrow flex items-center gap-3"><span className="h-0.5 w-8 bg-gold" />Now showing</div>
          <h1 className={movie.title.length > 22 ? 'long-title' : ''}>{movie.title}</h1>
          <div className="film-meta">
            {rating.count > 0 && <span className="inline-flex items-center gap-1.5"><Star className="text-gold fill-gold" size={15} />{rating.avg.toFixed(1)}/5</span>}
            <span className="age-rating">{movie.content_rating}</span>
            <span>{fmtDuration(movie.duration_minutes)}</span>
            {genres.length > 0 && <span>{genres.join(' / ')}</span>}
            <span>{movie.language}</span>
          </div>
          <p className="line-clamp-3">{movie.synopsis}</p>
          <div className="flex flex-wrap items-center gap-3">
            <Link to={`/movie/${movie.movie_id}`} className="btn btn-lg btn-primary"><Ticket size={18} />Book tickets</Link>
            <button className="btn btn-lg btn-outline" onClick={() => onTrailer(movie)}><Play size={15} fill="currentColor" />Trailer</button>
          </div>
        </div>
        {movies.length > 1 && (
          <div className="spotlight-controls">
            <div className="flex items-center gap-2.5 text-xs font-medium tabular-nums">
              {String(index + 1).padStart(2, '0')}
              <div className="film-track">
                {movies.map((m, i) => (
                  <button key={m.movie_id} aria-label={`Show ${m.title}`} aria-current={index === i} onClick={() => setSlide(i)} />
                ))}
              </div>
              <span className="text-white/75">{String(movies.length).padStart(2, '0')}</span>
            </div>
            <div className="flex gap-2">
              <button className="arrow-control" aria-label="Previous movie" onClick={() => step(-1)}><ChevronLeft size={19} /></button>
              <button className="arrow-control" aria-label="Next movie" onClick={() => step(1)}><ChevronRight size={19} /></button>
            </div>
          </div>
        )}
      </div>
    </section>
  );
}

function FinderField({ icon: Icon, label, children, ...props }) {
  return (
    <label className="finder-field">
      <Icon size={20} strokeWidth={1.7} />
      <span className="min-w-0 flex-1">
        <span className="text-xs text-fg3">{label}</span>
        <select aria-label={label} {...props}>{children}</select>
      </span>
      <ChevronDown size={16} />
    </label>
  );
}

function QuickBook({ movies }) {
  const nav = useNavigate();
  const days = nextDays(7);
  const cinemas = q.cinemas().filter((c) => c.cinema_status === 'ACTIVE');
  const go = (event) => {
    event.preventDefault();
    const params = new URLSearchParams(new FormData(event.currentTarget));
    const movie = params.get('movie');
    params.delete('movie');
    if (!params.get('cinema')) params.delete('cinema');
    nav(`/movie/${movie}?${params}`);
  };
  return (
    <form onSubmit={go} className="finder" aria-label="Quick booking">
      <div className="container-x finder-grid">
        <FinderField label="Cinema" icon={MapPin} name="cinema">
          <option value="">All cinemas</option>
          {cinemas.map((c) => <option value={c.cinema_id} key={c.cinema_id}>{c.cinema_name} · {c.city}</option>)}
        </FinderField>
        <FinderField label="Movie" icon={Clapperboard} name="movie" required>
          <option value="">Choose a movie</option>
          {movies.map((m) => <option value={m.movie_id} key={m.movie_id}>{m.title}</option>)}
        </FinderField>
        <FinderField label="Date" icon={CalendarDays} name="date">
          {days.map((d) => <option value={d.date} key={d.date}>{d.label}, {d.day} {d.month}</option>)}
        </FinderField>
        <button className="btn btn-secondary">Find showtimes <ArrowRight size={16} /></button>
      </div>
    </form>
  );
}

function NextShows() {
  const shows = q.showtimes().filter((s) => isBookable(s))
    .sort((a, b) => a.start_time.localeCompare(b.start_time)).slice(0, 5);
  if (!shows.length) return null;
  return (
    <section className="container-x section">
      <h2 className="section-title mb-5">Next showtimes</h2>
      {shows.map((s) => {
        const { cinema, screen, movie } = q.showFull(s.showtime_id);
        return (
          <Link to={`/book/seats/${s.showtime_id}`} key={s.showtime_id} className="show-row">
            <div><strong>{time12(s.start_time)}</strong><small>{relDay(s.start_time.slice(0, 10))}</small></div>
            <div><strong>{movie.title}</strong><small>{cinema.cinema_name} · {screen.screen_name}</small></div>
            <div className="hidden sm:block">{money(q.minPrice(s.showtime_id))}<small>{availability(s).free} seats left</small></div>
            <ArrowRight size={18} />
          </Link>
        );
      })}
    </section>
  );
}

export default function Home() {
  useDb();
  useDocumentTitle('');
  const { toast } = useUI();
  const [trailer, setTrailer] = useState(null);
  const [upcoming, setUpcoming] = useState(false);
  const [reminders, setReminders] = useStored('qissa_reminders', []);
  const showing = q.movies().filter((m) => m.movie_status === 'NOW_SHOWING');
  const soon = q.movies().filter((m) => m.movie_status === 'COMING_SOON');
  const listed = upcoming ? soon : showing;
  // Give titles with several reviews priority over a single five-star vote.
  const featured = showing.map((movie) => ({ movie, ...q.ratingOf(movie.movie_id) }))
    .sort((a, b) => b.count - a.count || b.avg - a.avg)
    .slice(0, 4).map(({ movie }) => movie);
  const promos = q.promotions().filter((p) => promoStatus(p) === 'ACTIVE').slice(0, 3);

  function remind(m) {
    if (reminders.includes(m.movie_id)) return toast.info(`${m.title} is already in your reminders.`);
    setReminders([...reminders, m.movie_id]);
    toast.success(`Reminder saved for ${m.title}.`);
  }
  async function copy(code) {
    try {
      await navigator.clipboard.writeText(code);
      toast.success('Promo code copied.');
    } catch { toast.info(`Enter ${code} at checkout.`); }
  }

  return (
    <>
      <Spotlight movies={featured} onTrailer={setTrailer} />
      {showing.length > 0 && <QuickBook movies={showing} />}
      <section className="container-x section">
        <div className="programme-head">
          <div className="flex gap-5 sm:gap-8">
            <button aria-pressed={!upcoming} onClick={() => setUpcoming(false)}>Now showing</button>
            <button aria-pressed={upcoming} onClick={() => setUpcoming(true)}>Coming soon</button>
          </div>
          <Link to={upcoming ? '/movies?status=COMING_SOON' : '/movies'} className="section-link">View all <ArrowRight size={15} /></Link>
        </div>
        <div className="film-rail" key={String(upcoming)}>
          {listed.map((m) => <MovieCard key={m.movie_id} movie={m} onTrailer={setTrailer} onRemind={remind} />)}
        </div>
        {!listed.length && <EmptyState title={upcoming ? 'No upcoming releases' : 'No films are showing right now'} text="Check back for the next programme." />}
      </section>
      <NextShows />
      {promos.length > 0 && (
        <section className="container-x section">
          <div className="flex items-center justify-between mb-5">
            <h2 className="section-title">Offers</h2>
            <Link to="/offers" className="section-link">All offers <ArrowRight size={15} /></Link>
          </div>
          <div className="grid gap-5 md:grid-cols-3">
            {promos.map((p) => (
              <div key={p.promotion_id} className="card card-pad flex flex-col gap-3">
                <h3 className="text-xl font-semibold">{p.discount_type === 'PERCENT' ? `${p.discount_value}%` : money(p.discount_value)} off</h3>
                <p className="text-sm text-fg2 flex-1">{p.description}</p>
                <div className="flex flex-wrap items-center justify-between gap-3 pt-3 border-t border-dashed border-line2 text-xs text-fg3">
                  <button onClick={() => copy(p.promo_code)} className="section-link text-gold">{p.promo_code} <Copy size={14} /></button>
                  Until {dateMed(p.valid_to)}
                </div>
              </div>
            ))}
          </div>
        </section>
      )}
      <TrailerModal movie={trailer} onClose={() => setTrailer(null)} />
    </>
  );
}
