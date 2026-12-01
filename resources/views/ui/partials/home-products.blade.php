{{-- Homepage packing products (also the shop_products component of CMS pages). --}}
@if(\App\Services\Mcp\CodedPageSnapshot::exporting())
{!! \App\Services\Mcp\Components::marker('shop_products', []) !!}
@else
@php
    $shopProducts = $shopProducts ?? (new \App\Repo\ProductClass())->getLandingProducts();
@endphp
            @if(isset($shopProducts) && $shopProducts->count())
            <div class="sh-grid sh-grid-2 sk-reveal">
                @foreach($shopProducts as $product)
                    @php
                        $img = $product->image
                            ? asset('storage/uploads/product-images/'.$product->image)
                            : asset('sk-assets/assets/images/frontend/product/1.png');
                        $sale = $product->sell_price - (($product->sell_price * $product->disc_amount) / 100);
                        $hasDisc = (float) $product->disc_amount > 0;
                    @endphp
                    <article class="sh-card">
                        <div class="sh-card-img" data-bg="{{ $img }}">
                            @if($hasDisc)
                                <span class="sh-badge">Sale</span>
                            @endif
                </div>
                        <div class="sh-card-body">
                            <p class="sh-product-name">{{ $product->p_name }}</p>
                            <div class="sh-price">
                                <span>AED {{ number_format($sale, 2) }}</span>
                                @if($hasDisc)
                                    <del>AED {{ number_format($product->sell_price, 2) }}</del>
                                @endif
                </div>
                            <form action="{{ route('cart.store') }}" method="POST" id="add_cart_{{ $product->id }}">
                                @csrf
                                <input type="hidden" value="{{ $product->id }}" name="id">
                                <input type="hidden" value="{{ $product->p_name }}" name="name">
                                <input type="hidden" value="{{ $sale }}" name="price">
                                <input type="hidden" value="{{ $product->image }}" name="image">
                                <input type="hidden" value="1" name="quantity">
                            </form>
                            <button type="submit" form="add_cart_{{ $product->id }}" class="sk-btn sk-btn-primary sh-add">
                                <i class="fas fa-shopping-cart"></i> Add to Cart
                            </button>
                        </div>
                    </article>
                @endforeach
            </div>
            @else
            <div class="sk-supplies sk-supplies-2 sk-reveal">
                <div class="sk-supply">
                    <div class="img" data-bg="{{ asset('sk-assets/assets/images/frontend/landing/inline-17.jpg') }}"></div>
                    <div class="b"><span class="h3">Box</span><p>Sturdy storage boxes for packing belongings before they go into your unit.</p><a href="{{ url('/shop') }}">Shop now <i class="fas fa-arrow-right"></i></a></div>
                </div>
                <div class="sk-supply">
                    <div class="img" data-bg="{{ asset('sk-assets/assets/images/frontend/landing/inline-19.jpg') }}"></div>
                    <div class="b"><span class="h3">Tape</span><p>Heavy-duty packing tape to keep your boxes sealed and secure.</p><a href="{{ url('/shop') }}">Shop now <i class="fas fa-arrow-right"></i></a></div>
                </div>
            </div>
            @endif
@endif
