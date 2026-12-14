import { CupSoda, IceCreamCone, Popcorn, Sandwich, Utensils } from 'lucide-react';

const icons = { SNACKS: Popcorn, MEALS: Sandwich, DRINKS: CupSoda, DESSERTS: IceCreamCone, COMBOS: Utensils };

export default function MenuIcon({ category }) {
  const Icon = icons[category] || Utensils;
  return <Icon size={26} strokeWidth={1.5} className="text-gold shrink-0 mt-0.5" aria-hidden="true" />;
}
