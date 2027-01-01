<?php

namespace Database\Seeders;

use App\Models\Catalog\CategoryTemplate;
use App\Models\Catalog\IndustryType;
use App\Models\Catalog\ProductTemplate;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Idempotent Master Catalog Seeder for Industry-Based Catalog Templates.
 *
 * Seeds 6 industries, 30 parent categories, 90 subcategories, and 360 items
 * (300 physical products + 60 services). Uses firstOrCreate on stable keys so
 * re-running never duplicates records, never overwrites Super Admin edits or
 * disabled flags, and never modifies customer catalogs.
 */
class IndustryCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $catalog = $this->catalogDefinition();

        foreach ($catalog as $industryIndex => $industryDef) {
            $industry = IndustryType::firstOrCreate(
                ['code' => $industryDef['code']],
                [
                    'uuid' => (string) Str::uuid(),
                    'name' => $industryDef['name'],
                    'description' => $industryDef['description'],
                    'icon' => $industryDef['icon'],
                    'is_active' => true,
                    'sort_order' => $industryIndex + 1,
                ]
            );

            $itemType = $industryDef['item_type'] ?? 'product';

            foreach ($industryDef['categories'] as $catIndex => $catDef) {
                $parentSlug = Str::slug($catDef['name']);
                $parentCategory = CategoryTemplate::firstOrCreate(
                    [
                        'industry_type_id' => $industry->id,
                        'slug' => $parentSlug,
                    ],
                    [
                        'uuid' => (string) Str::uuid(),
                        'parent_id' => null,
                        'name' => $catDef['name'],
                        'is_active' => true,
                        'sort_order' => $catIndex + 1,
                    ]
                );

                foreach ($catDef['subcategories'] as $subIndex => $subDef) {
                    $subSlug = Str::slug($catDef['name'].'-'.$subDef['name']);
                    $subCategory = CategoryTemplate::firstOrCreate(
                        [
                            'industry_type_id' => $industry->id,
                            'slug' => $subSlug,
                        ],
                        [
                            'uuid' => (string) Str::uuid(),
                            'parent_id' => $parentCategory->id,
                            'name' => $subDef['name'],
                            'is_active' => true,
                            'sort_order' => $subIndex + 1,
                        ]
                    );

                    foreach ($subDef['items'] as $itemIndex => $itemName) {
                        $itemSlug = Str::slug($itemName);
                        ProductTemplate::firstOrCreate(
                            [
                                'category_template_id' => $subCategory->id,
                                'slug' => $itemSlug,
                            ],
                            [
                                'uuid' => (string) Str::uuid(),
                                'name' => $itemName,
                                'item_type' => $itemType,
                                'description' => "{$itemName} ({$subDef['name']} — {$industryDef['name']})",
                                'suggested_price' => null, // Customer configures selling price
                                'currency' => 'USD',
                                'is_active' => true,
                                'sort_order' => $itemIndex + 1,
                            ]
                        );
                    }
                }
            }
        }
    }

    /**
     * 6 Industries x 5 Categories x 3 Subcategories x 4 Items = 360 Items (300 products + 60 services).
     *
     * @return array<int, array<string, mixed>>
     */
    private function catalogDefinition(): array
    {
        return [
            [
                'code' => 'retail_fashion',
                'name' => 'Retail & Fashion',
                'description' => 'Apparel, footwear, accessories, bags, and boutique fashion stores.',
                'icon' => 'Shirt',
                'item_type' => 'product',
                'categories' => [
                    [
                        'name' => 'Clothing',
                        'subcategories' => [
                            ['name' => 'T-Shirts', 'items' => ['Cotton T-Shirt', 'Oversized Graphic Tee', 'Polo Shirt', 'V-Neck Basic Tee']],
                            ['name' => 'Pants & Jeans', 'items' => ['Slim Fit Denim Jeans', 'Chino Trousers', 'Cargo Pants', 'Linen Wide-Leg Pants']],
                            ['name' => 'Outerwear', 'items' => ['Denim Jacket', 'Lightweight Windbreaker', 'Fleece Hoodie', 'Tailored Blazer']],
                        ],
                    ],
                    [
                        'name' => 'Footwear',
                        'subcategories' => [
                            ['name' => 'Sneakers', 'items' => ['Classic White Sneakers', 'Running Trainers', 'Canvas Low-Tops', 'Slip-On Sneakers']],
                            ['name' => 'Sandals', 'items' => ['Leather Slide Sandals', 'Beach Flip-Flops', 'Strappy Flat Sandals', 'Comfort Cork Sandals']],
                            ['name' => 'Formal Shoes', 'items' => ['Leather Oxford Shoes', 'Penny Loafers', 'Block Heel Pumps', 'Suede Chelsea Boots']],
                        ],
                    ],
                    [
                        'name' => 'Bags & Luggage',
                        'subcategories' => [
                            ['name' => 'Backpacks', 'items' => ['Everyday Canvas Backpack', 'Laptop Commuter Backpack', 'Mini Fashion Backpack', 'Waterproof Travel Pack']],
                            ['name' => 'Handbags', 'items' => ['Leather Tote Bag', 'Crossbody Sling Bag', 'Structured Shoulder Bag', 'Evening Clutch']],
                            ['name' => 'Wallets', 'items' => ['Bifold Leather Wallet', 'Zip-Around Long Wallet', 'Slim Card Holder', 'Coin Pouch']],
                        ],
                    ],
                    [
                        'name' => 'Accessories',
                        'subcategories' => [
                            ['name' => 'Eyewear', 'items' => ['Polarized Aviator Sunglasses', 'Wayfarer Sunglasses', 'Blue-Light Glasses', 'Round Metal Frame']],
                            ['name' => 'Headwear', 'items' => ['Cotton Baseball Cap', 'Reversible Bucket Hat', 'Knit Beanie', 'Straw Sun Hat']],
                            ['name' => 'Belts & Scarves', 'items' => ['Full-Grain Leather Belt', 'Woven Canvas Belt', 'Silk Neck Scarf', 'Cashmere Blend Wrap']],
                        ],
                    ],
                    [
                        'name' => 'Activewear',
                        'subcategories' => [
                            ['name' => 'Tops', 'items' => ['Dry-Fit Training Tee', 'Seamless Sports Bra', 'Racerback Tank Top', 'Long-Sleeve Compression Top']],
                            ['name' => 'Bottoms', 'items' => ['High-Waist Yoga Leggings', 'Mesh Running Shorts', 'Athletic Joggers', 'Cycling Shorts']],
                            ['name' => 'Gear', 'items' => ['Gym Duffel Bag', 'Microfiber Sports Towel', 'Cotton Crew Socks (3-Pack)', 'Sweatband Set']],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'restaurant_cafe_bar',
                'name' => 'Restaurant, Cafe & Bar',
                'description' => 'Coffee shops, bakeries, casual dining, fast food, and bars.',
                'icon' => 'Coffee',
                'item_type' => 'product',
                'categories' => [
                    [
                        'name' => 'Beverages',
                        'subcategories' => [
                            ['name' => 'Coffee', 'items' => ['Iced Latte', 'Americano', 'Cappuccino', 'Caramel Macchiato']],
                            ['name' => 'Tea', 'items' => ['Matcha Green Tea Latte', 'Thai Iced Tea', 'Peach Iced Tea', 'Jasmine Hot Tea']],
                            ['name' => 'Juice & Smoothies', 'items' => ['Fresh Orange Juice', 'Mango Smoothie', 'Passion Fruit Soda', 'Watermelon Shake']],
                        ],
                    ],
                    [
                        'name' => 'Food',
                        'subcategories' => [
                            ['name' => 'Burgers', 'items' => ['Chicken Burger', 'Classic Beef Burger', 'Double Cheeseburger', 'Crispy Fish Burger']],
                            ['name' => 'Pizza', 'items' => ['Margherita Pizza', 'Pepperoni Pizza', 'Hawaiian Pizza', 'BBQ Chicken Pizza']],
                            ['name' => 'Rice & Noodles', 'items' => ['Beef Lok Lak with Rice', 'Chicken Fried Rice', 'Pad Thai Noodles', 'Seafood Stir-Fry Noodles']],
                        ],
                    ],
                    [
                        'name' => 'Bakery & Snacks',
                        'subcategories' => [
                            ['name' => 'Pastries', 'items' => ['Butter Croissant', 'Chocolate Croissant', 'Cinnamon Roll', 'Blueberry Muffin']],
                            ['name' => 'Sandwiches', 'items' => ['Club Sandwich', 'Grilled Cheese Panini', 'Tuna Melt Baguette', 'Ham & Cheese Toastie']],
                            ['name' => 'Sides', 'items' => ['French Fries', 'Onion Rings', 'Garlic Bread', 'Crispy Chicken Wings']],
                        ],
                    ],
                    [
                        'name' => 'Desserts',
                        'subcategories' => [
                            ['name' => 'Cake', 'items' => ['New York Cheesecake', 'Chocolate Fudge Cake', 'Tiramisu Slice', 'Red Velvet Cake']],
                            ['name' => 'Ice Cream', 'items' => ['Vanilla Bean Scoop', 'Belgian Chocolate Scoop', 'Matcha Gelato', 'Strawberry Sundae']],
                            ['name' => 'Waffles & Crepes', 'items' => ['Belgian Honey Waffle', 'Nutella Banana Crepe', 'Berry Pancake Stack', 'Churros with Chocolate']],
                        ],
                    ],
                    [
                        'name' => 'Bar & Alcohol',
                        'subcategories' => [
                            ['name' => 'Beer', 'items' => ['Draft Lager Pint', 'Craft IPA Bottle', 'Wheat Beer Glass', 'Stout Pint']],
                            ['name' => 'Wine', 'items' => ['House Red Wine Glass', 'House White Wine Glass', 'Rosé Wine Glass', 'Prosecco Flute']],
                            ['name' => 'Cocktails', 'items' => ['Classic Mojito', 'Margarita', 'Gin & Tonic', 'Espresso Martini']],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'supermarket_minimart',
                'name' => 'Supermarket & Minimart',
                'description' => 'Grocery stores, convenience marts, fresh produce, and household essentials.',
                'icon' => 'ShoppingCart',
                'item_type' => 'product',
                'categories' => [
                    [
                        'name' => 'Drinks',
                        'subcategories' => [
                            ['name' => 'Soft Drinks', 'items' => ['Coca-Cola', 'Sprite Lemon-Lime', 'Fanta Orange', 'Pepsi Can']],
                            ['name' => 'Water & Energy', 'items' => ['Mineral Water 500ml', 'Sparkling Water', 'Red Bull Energy Drink', 'Electrolyte Sports Drink']],
                            ['name' => 'Ready-to-Drink', 'items' => ['Bottled Iced Green Tea', 'Canned Iced Coffee', 'Soy Milk Carton', 'Apple Juice Box']],
                        ],
                    ],
                    [
                        'name' => 'Snacks & Confectionery',
                        'subcategories' => [
                            ['name' => 'Chips & Crackers', 'items' => ['Classic Salted Potato Chips', 'BBQ Tortilla Chips', 'Cheese Crackers', 'Seaweed Crisp Pack']],
                            ['name' => 'Biscuits & Cookies', 'items' => ['Chocolate Chip Cookies', 'Butter Biscuits', 'Cream Wafer Roll', 'Oatmeal Digestive Pack']],
                            ['name' => 'Chocolate & Candy', 'items' => ['Milk Chocolate Bar', 'Dark Chocolate 70%', 'Mint Chewing Gum', 'Fruit Gummy Bears']],
                        ],
                    ],
                    [
                        'name' => 'Dairy & Bakery',
                        'subcategories' => [
                            ['name' => 'Milk & Yogurt', 'items' => ['Fresh Whole Milk 1L', 'Low-Fat Milk 1L', 'Greek Yogurt Cup', 'Drinking Yogurt Bottle']],
                            ['name' => 'Cheese & Butter', 'items' => ['Cheddar Cheese Slices', 'Salted Butter 250g', 'Cream Cheese Spread', 'Mozzarella Shredded']],
                            ['name' => 'Bread & Eggs', 'items' => ['White Sandwich Loaf', 'Whole Wheat Bread', 'Fresh Farm Eggs (10-Pack)', 'Burger Buns (4-Pack)']],
                        ],
                    ],
                    [
                        'name' => 'Pantry & Staples',
                        'subcategories' => [
                            ['name' => 'Rice & Noodles', 'items' => ['Jasmine Rice 5kg', 'Instant Ramen Cup', 'Spaghetti Pasta 500g', 'Rice Vermicelli Pack']],
                            ['name' => 'Sauces & Oils', 'items' => ['Vegetable Cooking Oil 1L', 'Soy Sauce Bottle', 'Fish Sauce Bottle', 'Tomato Ketchup']],
                            ['name' => 'Canned Goods', 'items' => ['Canned Tuna in Oil', 'Sardines in Tomato Sauce', 'Sweet Corn Kernel Can', 'Condensed Milk Can']],
                        ],
                    ],
                    [
                        'name' => 'Household Essentials',
                        'subcategories' => [
                            ['name' => 'Cleaning', 'items' => ['Dishwashing Liquid', 'Laundry Detergent 2kg', 'Multi-Surface Spray', 'Floor Cleaner 1L']],
                            ['name' => 'Paper Goods', 'items' => ['Toilet Tissue (6-Roll)', 'Facial Tissue Box', 'Kitchen Paper Towels', 'Trash Bags Roll']],
                            ['name' => 'Personal Basics', 'items' => ['Bath Soap Bar', 'Pocket Wet Wipes', 'Cotton Swabs Pack', 'Hand Sanitizer Gel']],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'electronics_mobile',
                'name' => 'Electronics & Mobile',
                'description' => 'Smartphones, computers, audio gear, cables, and mobile accessories.',
                'icon' => 'Smartphone',
                'item_type' => 'product',
                'categories' => [
                    [
                        'name' => 'Accessories',
                        'subcategories' => [
                            ['name' => 'Chargers', 'items' => ['USB-C Charger', '65W GaN Fast Charger', 'MagSafe Wireless Charger', 'Dual-Port Car Charger']],
                            ['name' => 'Cables & Adapters', 'items' => ['USB-C to USB-C Cable 1m', 'USB-C to Lightning Cable', 'HDMI 2.1 Cable 2m', 'USB-C Multiport Hub']],
                            ['name' => 'Cases & Protection', 'items' => ['Tempered Glass Screen Protector', 'Clear Silicone Phone Case', 'MagSafe Leather Case', 'Camera Lens Protector']],
                        ],
                    ],
                    [
                        'name' => 'Mobile Devices',
                        'subcategories' => [
                            ['name' => 'Smartphones', 'items' => ['Flagship 5G Smartphone 256GB', 'Mid-Range Android Phone 128GB', 'Budget Dual-SIM Smartphone', 'Compact 5G Smartphone']],
                            ['name' => 'Tablets', 'items' => ['11-Inch Wi-Fi Tablet', '10-Inch Kids Tablet', 'Pro Stylus Tablet 256GB', 'E-Ink Reader']],
                            ['name' => 'Wearables', 'items' => ['GPS Smartwatch', 'Fitness Tracker Band', 'Smart Ring', 'Kids GPS Watch']],
                        ],
                    ],
                    [
                        'name' => 'Audio',
                        'subcategories' => [
                            ['name' => 'Earbuds', 'items' => ['Active Noise-Cancelling Earbuds', 'True Wireless Sport Earbuds', 'USB-C Wired Earphones', 'Budget Bluetooth Earbuds']],
                            ['name' => 'Headphones', 'items' => ['Over-Ear ANC Headphones', 'Studio Monitor Headphones', 'Gaming Headset with Mic', 'Foldable On-Ear Headphones']],
                            ['name' => 'Speakers', 'items' => ['Portable Waterproof Speaker', 'Desktop Bluetooth Speaker', 'Smart Wi-Fi Speaker', 'Soundbar with Subwoofer']],
                        ],
                    ],
                    [
                        'name' => 'Computers & Peripherals',
                        'subcategories' => [
                            ['name' => 'Input Devices', 'items' => ['Wireless Ergonomic Mouse', 'Mechanical Keyboard', 'Bluetooth Slim Keyboard', 'Drawing Pen Tablet']],
                            ['name' => 'Storage', 'items' => ['1TB Portable SSD', '128GB USB 3.2 Flash Drive', '256GB MicroSD Card', '2TB External Hard Drive']],
                            ['name' => 'Power & Stands', 'items' => ['20000mAh Power Bank', '10000mAh Slim Power Bank', 'Aluminum Laptop Stand', 'Surge Protector Power Strip']],
                        ],
                    ],
                    [
                        'name' => 'Smart Home & Cameras',
                        'subcategories' => [
                            ['name' => 'Smart Home', 'items' => ['Wi-Fi Smart Bulb', 'Smart Power Plug', 'Indoor Security Camera', 'Smart Door Sensor']],
                            ['name' => 'Networking', 'items' => ['Wi-Fi 6 Dual-Band Router', 'Mesh Wi-Fi Node', '4G LTE Pocket Router', 'Cat6 Ethernet Cable 5m']],
                            ['name' => 'Camera Gear', 'items' => ['Action Camera 4K', 'Smartphone Gimbal Stabilizer', 'LED Ring Light with Tripod', 'Clip-On Wireless Microphone']],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'pharmacy_health',
                'name' => 'Pharmacy & Health',
                'description' => 'Pharmacies, wellness shops, personal care, and medical supplies.',
                'icon' => 'HeartPulse',
                'item_type' => 'product',
                'categories' => [
                    [
                        'name' => 'Personal Care',
                        'subcategories' => [
                            ['name' => 'Oral Care', 'items' => ['Toothpaste', 'Soft Bristle Toothbrush', 'Antiseptic Mouthwash', 'Dental Floss Picks']],
                            ['name' => 'Skin Care', 'items' => ['Gentle Facial Cleanser', 'SPF 50+ Sunscreen Lotion', 'Daily Hydrating Moisturizer', 'Aloe Vera Soothing Gel']],
                            ['name' => 'Hair & Body', 'items' => ['Anti-Dandruff Shampoo', 'Nourishing Hair Conditioner', 'Sensitive Body Wash', 'Roll-On Deodorant']],
                        ],
                    ],
                    [
                        'name' => 'OTC Medicine',
                        'subcategories' => [
                            ['name' => 'Pain & Fever', 'items' => ['Paracetamol 500mg Box', 'Ibuprofen 200mg Pack', 'Cooling Fever Patch', 'Muscle Relief Balm']],
                            ['name' => 'Cold & Allergy', 'items' => ['Throat Lozenges Pack', 'Saline Nasal Spray', 'Antihistamine Tablets', 'Herbal Cough Syrup']],
                            ['name' => 'Digestive Care', 'items' => ['Antacid Chewable Tablets', 'Oral Rehydration Salts', 'Probiotic Capsules', 'Activated Charcoal Pack']],
                        ],
                    ],
                    [
                        'name' => 'Vitamins & Supplements',
                        'subcategories' => [
                            ['name' => 'Daily Vitamins', 'items' => ['Vitamin C 1000mg', 'Daily Multivitamin Bottle', 'Vitamin D3 Softgels', 'Vitamin B-Complex']],
                            ['name' => 'Minerals & Omega', 'items' => ['Omega-3 Fish Oil', 'Calcium + Magnesium', 'Zinc Immune Tablets', 'Iron + Folic Acid']],
                            ['name' => 'Wellness', 'items' => ['Collagen Peptide Powder', 'Melatonin Sleep Support', 'Electrolyte Effervescent Tubes', 'Green Tea Extract']],
                        ],
                    ],
                    [
                        'name' => 'First Aid & Medical',
                        'subcategories' => [
                            ['name' => 'Wound Care', 'items' => ['Adhesive Bandages Assorted', 'Sterile Gauze Pads', 'Antiseptic Solution 100ml', 'Medical Paper Tape']],
                            ['name' => 'Diagnostics', 'items' => ['Digital Oral Thermometer', 'Upper Arm Blood Pressure Monitor', 'Fingertip Pulse Oximeter', 'Blood Glucose Test Strips']],
                            ['name' => 'Protective Supplies', 'items' => ['Surgical Face Masks (50-Pack)', 'Nitrile Exam Gloves Box', '70% Rubbing Alcohol Spray', 'Instant Cold Compress']],
                        ],
                    ],
                    [
                        'name' => 'Mother & Baby',
                        'subcategories' => [
                            ['name' => 'Baby Care', 'items' => ['Unscented Baby Wipes', 'Tear-Free Baby Wash', 'Diaper Rash Cream', 'Baby Nail Clipper Set']],
                            ['name' => 'Feeding', 'items' => ['Anti-Colic Feeding Bottle', 'Silicone Pacifier', 'Infant Formula Tin', 'Bottle Brush & Cleanser']],
                            ['name' => 'Maternity', 'items' => ['Prenatal Vitamins', 'Nursing Pads Box', 'Stretch Mark Cream', 'Maternity Herbal Tea']],
                        ],
                    ],
                ],
            ],
            [
                'code' => 'services_other',
                'name' => 'Services & Other',
                'description' => 'Repair shops, salons, cleaning, consulting, and service-based businesses.',
                'icon' => 'Wrench',
                'item_type' => 'service',
                'categories' => [
                    [
                        'name' => 'Maintenance',
                        'subcategories' => [
                            ['name' => 'Repair', 'items' => ['Phone Repair', 'Laptop Screen Replacement', 'Battery Replacement Service', 'Charging Port Repair']],
                            ['name' => 'Appliance Service', 'items' => ['Air Conditioner Cleaning', 'AC Gas Refill Service', 'Washing Machine Repair', 'Refrigerator Diagnostics']],
                            ['name' => 'Auto & Moto Care', 'items' => ['Motorbike Oil Change', 'Car Exterior Wash & Wax', 'Full Interior Detailing', 'Tire Puncture Repair']],
                        ],
                    ],
                    [
                        'name' => 'Beauty & Wellness',
                        'subcategories' => [
                            ['name' => 'Hair Salon', 'items' => ['Classic Haircut & Styling', 'Hair Wash & Blow Dry', 'Hair Coloring Session', 'Keratin Smoothing Treatment']],
                            ['name' => 'Spa & Massage', 'items' => ['60-Min Traditional Massage', 'Aromatherapy Oil Massage', 'Foot Reflexology 45-Min', 'Deep Tissue Back Massage']],
                            ['name' => 'Nails & Facial', 'items' => ['Gel Manicure', 'Spa Pedicure', 'Hydrating Facial Treatment', 'Eyebrow Shaping']],
                        ],
                    ],
                    [
                        'name' => 'Cleaning & Laundry',
                        'subcategories' => [
                            ['name' => 'Laundry', 'items' => ['Wash & Fold (Per Kg)', 'Express Same-Day Laundry', 'Steam Ironing Service', 'Comforter & Blanket Wash']],
                            ['name' => 'Dry Cleaning', 'items' => ['Suit Dry Cleaning', 'Dress Shirt Press', 'Evening Gown Dry Clean', 'Curtain Dry Cleaning']],
                            ['name' => 'Home & Office', 'items' => ['Deep Home Cleaning (2-Hr)', 'Office Sanitization', 'Sofa Steam Cleaning', 'Move-In / Move-Out Clean']],
                        ],
                    ],
                    [
                        'name' => 'Print & Business',
                        'subcategories' => [
                            ['name' => 'Printing', 'items' => ['Color Document Printing', 'Business Cards (100 pcs)', 'Vinyl Banner Print', 'Lamination & Binding']],
                            ['name' => 'Design & Media', 'items' => ['Logo Design Package', 'Social Media Poster Design', 'ID / Passport Photo Print', 'Product Photography Session']],
                            ['name' => 'IT & Consulting', 'items' => ['Software Installation & Setup', 'Data Backup & Recovery', 'Network Wi-Fi Setup', '1-Hour Technical Consultation']],
                        ],
                    ],
                    [
                        'name' => 'Education & Fitness',
                        'subcategories' => [
                            ['name' => 'Fitness Classes', 'items' => ['Day Gym Pass', 'Monthly Gym Membership', 'Personal Training Session', 'Group Yoga Class']],
                            ['name' => 'Tutoring', 'items' => ['1-Hour English Tutoring', '1-Hour Math Tutoring', 'Computer Skills Workshop', 'Exam Prep Coaching']],
                            ['name' => 'Bookings & Rentals', 'items' => ['Meeting Room Rental (1-Hr)', 'Coworking Day Pass', 'Equipment Rental (Daily)', 'Event Space Booking']],
                        ],
                    ],
                ],
            ],
        ];
    }
}
