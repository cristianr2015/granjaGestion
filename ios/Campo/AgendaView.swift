import SwiftUI
import Foundation
import EventKitUI
import WebKit

private struct SaleList: Decodable {
    struct Sale: Decodable {
        let id: Int
        let species: String
        let customer: String?
        let delivered_on: String
        let status: String
        let cancelled: Int?
    }
    let sales: [Sale]
}

private struct RaffleList: Decodable {
    struct Raffle: Decodable {
        let id: Int
        let name: String
        let draw_on: String
    }
    let raffles: [Raffle]
}

private struct AgendaEntry: Identifiable {
    let id: String
    let title: String
    let subtitle: String
    let day: String
    let icon: String

    var date: Date? {
        let parts = day.split(separator: "-").compactMap { Int($0) }
        guard parts.count == 3 else { return nil }
        return Calendar(identifier: .gregorian).date(from:
            DateComponents(year: parts[0], month: parts[1], day: parts[2]))
    }
}

private enum AgendaError: Error { case session, unavailable }

private struct AgendaClient {
    let cookie: String

    func fetch<T: Decodable>(_ action: String) async throws -> T {
        let url = CampoWeb.origin.appendingPathComponent("api")
        var parts = URLComponents(url: url, resolvingAgainstBaseURL: false)!
        parts.queryItems = [URLQueryItem(name: "action", value: action)]
        var request = URLRequest(url: parts.url!, cachePolicy: .reloadIgnoringLocalCacheData, timeoutInterval: 15)
        request.setValue(cookie, forHTTPHeaderField: "Cookie")
        let settings = URLSessionConfiguration.ephemeral
        settings.httpShouldSetCookies = false
        let session = URLSession(configuration: settings)
        defer { session.finishTasksAndInvalidate() }
        let (body, response) = try await session.data(for: request)
        guard let http = response as? HTTPURLResponse else { throw AgendaError.unavailable }
        if http.statusCode == 401 { throw AgendaError.session }
        guard http.statusCode == 200 else { throw AgendaError.unavailable }
        return try JSONDecoder().decode(T.self, from: body)
    }

    func entries() async throws -> [AgendaEntry] {
        async let sales: SaleList = fetch("weightedSales")
        async let raffles: RaffleList = fetch("raffles")
        let (orders, draws) = try await (sales, raffles)
        let deliveries = orders.sales.filter { $0.status == "pending" && ($0.cancelled ?? 0) == 0 }
            .map { sale in
                AgendaEntry(id: "sale-\(sale.id)", title: "Entrega de \(sale.species)",
                    subtitle: sale.customer ?? "Venta", day: sale.delivered_on, icon: "shippingbox")
            }
        let formatter = DateFormatter()
        formatter.locale = Locale(identifier: "en_US_POSIX")
        formatter.timeZone = TimeZone(identifier: "America/Argentina/Buenos_Aires")
        formatter.dateFormat = "yyyy-MM-dd"
        let today = formatter.string(from: Date())
        let events = draws.raffles.filter { $0.draw_on >= today }.map { raffle in
            AgendaEntry(id: "raffle-\(raffle.id)", title: "Sorteo", subtitle: raffle.name,
                day: raffle.draw_on, icon: "ticket")
        }
        return (deliveries + events).sorted { $0.day < $1.day }
    }
}

struct AgendaView: View {
    let web: CampoWeb
    @State private var entries: [AgendaEntry] = []
    @State private var event: AgendaEntry?
    @State private var message = ""
    @State private var loading = true

    var body: some View {
        NavigationStack {
            List(entries) { item in
                HStack(spacing: 14) {
                    Image(systemName: item.icon).foregroundStyle(Color("CampoGreen"))
                    VStack(alignment: .leading, spacing: 4) {
                        Text(item.day.split(separator: "-").reversed().joined(separator: "/"))
                            .font(.caption).foregroundStyle(.secondary)
                        Text(item.title).font(.headline)
                        Text(item.subtitle).foregroundStyle(.secondary)
                    }
                    Spacer()
                    Button("Agregar al calendario", systemImage: "calendar.badge.plus") { event = item }
                        .labelStyle(.iconOnly).buttonStyle(.borderless)
                        .disabled(item.date == nil)
                }
                .padding(.vertical, 6)
            }
            .overlay {
                if loading { ProgressView() }
                else if entries.isEmpty {
                    ContentUnavailableView(message, systemImage: "calendar")
                }
            }
            .navigationTitle("Agenda")
            .toolbar {
                ToolbarItem(placement: .topBarTrailing) {
                    Button("Actualizar", systemImage: "arrow.clockwise") { Task { await load() } }
                        .disabled(loading)
                }
            }
            .refreshable { await load() }
            .task { await load() }
            .onDisappear { entries = [] }
            .sheet(item: $event) { entry in
                CalendarEditor(entry: entry)
            }
        }
    }

    @MainActor
    private func load() async {
        loading = true
        defer { loading = false }
        let store = web.page.configuration.websiteDataStore.httpCookieStore
        let cookies: [HTTPCookie] = await withCheckedContinuation { continuation in
            store.getAllCookies { continuation.resume(returning: $0) }
        }
        guard let cookie = cookies.first(where: {
            $0.name == "CAMPOSESSION" && $0.domain == CampoWeb.origin.host && $0.isSecure
        }) else {
            entries = []
            message = "Iniciá sesión en la pestaña Campo."
            return
        }
        let header = HTTPCookie.requestHeaderFields(with: [cookie])["Cookie"] ?? ""
        do {
            let result = try await AgendaClient(cookie: header).entries()
            guard !Task.isCancelled else { return }
            entries = result
            message = "Sin entregas pendientes ni próximos sorteos."
        } catch AgendaError.session {
            entries = []
            message = "Iniciá sesión en la pestaña Campo."
        } catch {
            entries = []
            message = "No se pudo cargar la agenda. Volvé a intentarlo."
        }
    }
}

private struct CalendarEditor: UIViewControllerRepresentable {
    let entry: AgendaEntry
    @Environment(\.dismiss) private var dismiss

    final class Coordinator: NSObject, EKEventEditViewDelegate {
        let store = EKEventStore()
        let dismiss: DismissAction

        init(dismiss: DismissAction) { self.dismiss = dismiss }

        func eventEditViewController(_ controller: EKEventEditViewController, didCompleteWith action: EKEventEditViewAction) {
            dismiss()
        }
    }

    func makeCoordinator() -> Coordinator { Coordinator(dismiss: dismiss) }

    func makeUIViewController(context: Context) -> EKEventEditViewController {
        let controller = EKEventEditViewController()
        let store = context.coordinator.store
        let event = EKEvent(eventStore: store)
        event.title = "Campo · " + entry.title
        event.isAllDay = true
        let date = entry.date ?? Date()
        event.startDate = date
        event.endDate = Calendar.current.date(byAdding: .day, value: 1, to: date)
        controller.eventStore = store
        controller.event = event
        controller.editViewDelegate = context.coordinator
        return controller
    }

    func updateUIViewController(_ controller: EKEventEditViewController, context: Context) {}
}
